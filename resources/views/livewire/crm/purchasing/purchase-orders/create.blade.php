@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.purchase-orders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.purchase-orders') }}</a>
        <span aria-hidden="true">/</span> {{ __('purchasing.create.title') }}
    </nav>
    <h1 class="mb-1 text-[22px] font-bold">{{ __('purchasing.create.title') }}</h1>
    <ol class="mb-5 flex gap-3 text-[13px]" aria-label="{{ __('purchasing.create.steps') }}">
        <li class="font-semibold text-primary" aria-current="step">1. {{ __('purchasing.create.step_header') }}</li>
        <li class="text-ink-soft">2. {{ __('purchasing.create.step_lines') }}</li>
    </ol>

    <form wire:submit="continueToLines" class="flex max-w-2xl flex-col gap-4" novalidate>
        @if ($errors->any())
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-data x-init="$el.focus()" data-error-summary>
                <ul class="list-disc pl-5">@foreach ($errors->getMessages() as $key => $messages)<li><a href="#{{ $key === 'expectedAt' ? 'po-expected-at' : 'po-supplier-search' }}" class="underline" data-error-link="{{ $key }}">{{ $messages[0] }}</a></li>@endforeach</ul>
            </div>
        @endif

        <section class="rounded-[14px] border border-line bg-white px-4 py-4 sm:px-4.5" data-supplier-picker
                 x-data="{ active: -1, options() { return [...$el.querySelectorAll('[role=option]:not([aria-disabled=true])')]; },
                           move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: 'nearest' }); } }">
            <label for="po-supplier-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchasing.fields.supplier') }}</label>
            @if ($this->supplier)
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-[11px] border border-primary bg-primary-light px-3 py-2.5" data-picked-supplier>
                    <span>
                        <b>{{ $this->supplier->displayName() }}</b>
                        <span class="block text-[12.5px] text-ink-soft">{{ $this->supplier->is_foreign ? collect([$this->supplier->country, $this->supplier->foreign_registration_no])->filter()->implode(' · ') : __('purchasing.fields.stir').' '.$this->supplier->tax_id }}</span>
                    </span>
                    <button type="button" wire:click="clearSupplier" class="inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('purchasing.create.change_supplier') }}</button>
                </div>
                @if ($this->supplier->status === \App\Enums\CompanyStatus::Blocked)
                    <p class="mt-1.5 text-[12.5px] font-semibold text-bad-fg" role="alert">{{ __('purchase_orders.errors.supplier_blocked') }}</p>
                @endif
                @if ($this->supplier->is_foreign && blank($this->supplier->external_1c_id))
                    <p class="mt-1.5 text-[12.5px] text-ink-soft" data-foreign-hint>{{ __('purchasing.one_c.manual_link_hint') }}</p>
                @endif
            @else
                <input id="po-supplier-search" type="search" autocomplete="off" wire:model.live.debounce.300ms="supplierSearch"
                       role="combobox" aria-autocomplete="list" aria-controls="po-supplier-results" aria-expanded="{{ $searchLong ? 'true' : 'false' }}"
                       x-bind:aria-activedescendant="active >= 0 ? 'po-supplier-' + active : null" aria-describedby="po-supplier-hint"
                       @error('supplier') aria-invalid="true" @enderror
                       x-on:input="active = -1" x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                       x-on:keydown.enter.prevent="if (active >= 0) { options()[active]?.click(); }"
                       placeholder="{{ __('purchasing.create.supplier_search') }}" class="{{ $inputClass }}">
                <p id="po-supplier-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('crm.offer_editor.min_chars') }}</p>
                @if ($searchLong)
                    <ul id="po-supplier-results" role="listbox" aria-label="{{ __('purchasing.fields.supplier') }}" class="mt-2 max-h-80 divide-y divide-line overflow-y-auto rounded-[9px] border border-line">
                        @forelse ($this->supplierResults as $company)
                            @php($blocked = $company->status === \App\Enums\CompanyStatus::Blocked)
                            <li id="po-supplier-{{ $loop->index }}" role="option" aria-selected="false" @if ($blocked) aria-disabled="true" @endif wire:key="supplier-{{ $company->id }}"
                                @unless ($blocked) wire:click="pickSupplier({{ $company->id }})" @endunless
                                x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                @class(['flex min-h-11 flex-wrap items-center justify-between gap-2 px-3 py-2', 'cursor-pointer hover:bg-muted-bg' => ! $blocked, 'cursor-not-allowed opacity-60' => $blocked])>
                                <span><b class="break-words">{{ $company->displayName() }}</b><span class="block text-xs text-ink-soft">{{ $company->tax_id ?? $company->country }}</span></span>
                                @if ($blocked)<x-crm.badge tone="bad">{{ __('purchasing.create.blocked') }}</x-crm.badge>@endif
                            </li>
                        @empty
                            <li class="px-3 py-3 text-sm text-ink-soft" role="presentation">{{ __('purchasing.create.no_suppliers') }}</li>
                        @endforelse
                    </ul>
                @endif
            @endif
            @error('supplier')<p class="mt-1.5 text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </section>

        <section class="grid gap-3 rounded-[14px] border border-line bg-white px-4 py-4 sm:grid-cols-2 sm:px-4.5">
            <div>
                <label for="po-expected-at" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchasing.fields.expected_at') }} <span class="font-normal text-ink-soft">({{ __('purchasing.create.optional') }})</span></label>
                <input id="po-expected-at" type="date" wire:model="expectedAt" class="{{ $inputClass }}" @error('expectedAt') aria-invalid="true" aria-describedby="po-expected-at-error" @enderror>
                @error('expectedAt')<p id="po-expected-at-error" class="mt-1 text-[12.5px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="po-supplier-ref" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchasing.fields.supplier_ref') }}</label>
                <input id="po-supplier-ref" type="text" maxlength="64" wire:model="supplierRef" class="{{ $inputClass }}">
            </div>
            <div>
                <label for="po-language" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchasing.fields.language') }}</label>
                <select id="po-language" wire:model="language" class="{{ $inputClass }} cursor-pointer">
                    <option value="">{{ __('purchasing.create.language_default') }}</option>
                    @foreach (config('crm.locales') as $locale)
                        <option value="{{ $locale }}">{{ config("crm.locale_names.{$locale}", strtoupper($locale)) }}</option>
                    @endforeach
                </select>
            </div>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 self-end text-sm sm:text-[13px]">
                <dt class="text-ink-soft">{{ __('purchasing.fields.warehouse') }}</dt><dd data-warehouse>{{ $warehouse?->code ?? '—' }} · {{ $warehouse?->name }}</dd>
                <dt class="text-ink-soft">{{ __('purchasing.fields.currency_only') }}</dt><dd data-currency>UZS</dd>
            </dl>
            <div class="sm:col-span-2">
                <label for="po-notes" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('purchasing.fields.notes') }}</label>
                <textarea id="po-notes" rows="3" maxlength="5000" wire:model="notes" class="{{ $inputClass }} py-2"></textarea>
            </div>
        </section>

        <div>
            <button type="submit" @disabled($this->supplier === null || $this->supplier->status === \App\Enums\CompanyStatus::Blocked) wire:loading.attr="disabled"
                    class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] bg-primary px-5 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60 sm:text-[13px]" data-action="continue">
                {{ __('purchasing.create.continue') }} <x-crm.icon name="chevron-right" :size="15" />
            </button>
        </div>
    </form>
</div>
