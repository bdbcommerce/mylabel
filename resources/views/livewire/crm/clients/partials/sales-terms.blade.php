{{--
    Sales terms (spec §4.6): price type (Dealer/Integrator admin only; a change always confirms with the open documents
    that re-price), the built contract-type radios with their confirm, payment terms + credit limit (admin, finance;
    information only until S11).
--}}
@php($type = $company->contract_type)
@php($switchDialogs = collect(\App\Enums\ContractType::cases())->mapWithKeys(fn ($option) => [$option->value => [
    'title' => __('orders.client.switch_title', ['type' => mb_strtolower($option->label())]),
    'body' => collect([
        __('orders.client.switch_body.'.$option->value),
        $currentAnnual && $option === \App\Enums\ContractType::PerOrder ? trans_choice('orders.client.switch_keeps_annual', $currentAnnual->orders_count, ['number' => $currentAnnual->number, 'year' => $currentAnnual->year, 'count' => $currentAnnual->orders_count]) : null,
    ])->filter()->implode(' '),
    'confirm' => __('orders.client.switch_confirm'),
    'busy' => __('crm.settings.saving'),
    'tone' => 'primary',
]]))
@php($repricing = $this->repricing)
<section @class([$editing === 'terms' || $editing === 'credit' ? $editingCard : $card]) aria-labelledby="st-title" data-terms-card>
    <div class="{{ $head }}">
        <div class="min-w-0 flex-1">
            <h2 id="st-title" class="text-[15px] font-bold">{{ __('companies.terms.title') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('companies.terms.hint') }}</p>
        </div>
    </div>
    <div class="{{ $body }} flex flex-col gap-4">
        {!! $savedLine('terms') !!}
        {!! $savedLine('credit') !!}

        {{-- Price type --}}
        <div data-price-type>
            @if ($editing === 'terms')
                <form x-data="{ original: @js((string) $company->price_type_id) }"
                      x-on:submit.prevent="if ($wire.terms.price_type_id === original) { $wire.cancelEdit(); return; }
                          $store.confirm.ask({ title: @js(__('companies.terms.price_type_confirm_title')),
                              body: @js(__('companies.terms.price_type_confirm_body', ['offers' => $repricing['offers'], 'orders' => $repricing['orders']])),
                              confirm: @js(__('crm.settings.save')), tone: 'primary', action: () => $wire.saveTerms() })" novalidate>
                    <label for="f-terms-price-type" class="{{ $lbl }}">{{ __('companies.fields.price_type') }}</label>
                    <select id="f-terms-price-type" wire:model="terms.price_type_id" class="{{ $input }}" data-field="price_type">
                        @if ($can['admin'])<option value="">—</option>@endif
                        @foreach ($priceTypes as $priceTypeOption)
                            @php($allowed = \App\Services\Pricing\DefaultPriceType::mayAssign(auth()->user(), $priceTypeOption) || $priceTypeOption->id === $company->price_type_id)
                            <option value="{{ $priceTypeOption->id }}" @disabled(! $allowed) wire:key="st-pt-{{ $priceTypeOption->id }}">{{ $priceTypeOption->name }}{{ $allowed ? '' : ' — '.__('companies.terms.admin_only_short') }}</option>
                        @endforeach
                    </select>
                    @unless ($can['admin'])<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('companies.terms.admin_only_hint') }}</p>@endunless
                    @error('terms.price_type_id')<p class="mt-1 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror
                    <div class="mt-3 flex justify-end gap-2">
                        <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                        <button type="submit" class="{{ $btnPrimary }}" data-action="save-terms">{{ __('crm.settings.save') }}</button>
                    </div>
                </form>
            @else
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm text-ink-soft sm:text-[13px]">{{ __('companies.fields.price_type') }}:</span>
                    <b class="text-sm sm:text-[13px]" data-price-type-name>{{ $company->priceType?->name ?? '—' }}</b>
                    @if ($can['terms'] && $editing === null)
                        <button type="button" wire:click="startEdit('terms')" class="{{ $btn }} ml-auto" data-action="edit-terms">{{ __('companies.edit') }}</button>
                    @endif
                </div>
            @endif
        </div>

        {{-- Contract type (built radios, data-contract-card kept) --}}
        <div class="border-t border-line pt-4" data-contract-card>
            <h3 class="text-sm font-bold sm:text-[13px]">{{ __('orders.contract.label') }}</h3>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('orders.client.intro') }}</p>
            @if ($type === null)
                <p class="mt-2 rounded-lg bg-warn-bg px-3 py-2 text-[13px] text-warn-fg" data-type-not-set>{{ __('orders.client.not_set') }}</p>
            @endif
            @if ($canManage)
                <fieldset class="mt-2">
                    <legend class="sr-only">{{ __('orders.client.type_legend') }}</legend>
                    <div class="flex flex-col gap-1.5">
                        @foreach (\App\Enums\ContractType::cases() as $option)
                            <label wire:key="contract-type-{{ $option->value }}-{{ $type?->value ?? 'none' }}" class="flex min-h-11 cursor-pointer items-start gap-3 rounded-[11px] border border-line px-3 py-2.5 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                <input type="radio" name="contract-type" value="{{ $option->value }}" class="mt-1 accent-primary" @checked($type === $option) data-contract-type="{{ $option->value }}"
                                       x-on:change="const radio = $el; $store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($switchDialogs[$option->value]) }}, {
                                           action: () => $wire.setContractType(@js($option->value)),
                                           onCancel: () => { radio.checked = false; const current = document.querySelector('[data-contract-type={{ $type?->value ?? '__none' }}]'); if (current) { current.checked = true; } },
                                       }))">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-semibold">{{ $option->label() }}</span>
                                    <span class="block text-[12.5px] text-ink-soft">{{ $option->hint() }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @else
                <p class="mt-2 text-sm" data-contract-type-text><span class="text-ink-soft">{{ __('orders.client.type_legend') }}:</span> <b>{{ $type?->label() ?? __('orders.contract.type_not_set') }}</b></p>
            @endif
        </div>

        {{-- Payment terms + credit limit --}}
        <div class="border-t border-line pt-4" data-credit>
            @if ($editing === 'credit')
                <form wire:submit="saveCredit" class="flex flex-col gap-3" novalidate>
                    <div class="grid gap-3 sm:grid-cols-2">
                        {!! $field('credit.payment_terms_days', __('companies.fields.payment_terms_days'), 'number') !!}
                        {!! $field('credit.credit_limit', __('companies.fields.credit_limit'), 'number') !!}
                    </div>
                    <p class="text-[12.5px] text-ink-soft">{{ __('companies.terms.credit_info_only') }}</p>
                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="cancelEdit" class="{{ $btn }}">{{ __('crm.offer_editor.cancel') }}</button>
                        <button type="submit" class="{{ $btnPrimary }}" data-action="save-credit">{{ __('crm.settings.save') }}</button>
                    </div>
                </form>
            @else
                <dl class="{{ $kv }}">
                    <dt class="text-ink-soft">{{ __('companies.fields.payment_terms_days') }}</dt>
                    <dd>{{ $company->payment_terms_days === null ? '—' : trans_choice('companies.terms.days', $company->payment_terms_days, ['count' => $company->payment_terms_days]) }}</dd>
                    <dt class="text-ink-soft">{{ __('companies.fields.credit_limit') }}</dt>
                    <dd>@if ($company->credit_limit === null){{ __('companies.terms.no_limit') }}@else<x-crm.money :amount="$company->credit_limit" />@endif</dd>
                </dl>
                @if ($can['credit'] && $editing === null)
                    <button type="button" wire:click="startEdit('credit')" class="{{ $btn }} mt-3" data-action="edit-credit">{{ __('companies.edit') }}</button>
                @else
                    <p class="mt-2 text-[12.5px] text-ink-soft">{{ __('companies.terms.credit_by_finance') }}</p>
                @endif
            @endif
        </div>
    </div>
</section>
