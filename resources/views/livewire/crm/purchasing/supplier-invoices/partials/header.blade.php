{{--
    "Hujjat maʼlumotlari" (spec §3.2): supplier (by STIR; select of approved suppliers), number, date, currency, due
    date — editable while $editing; bank details and the document total are read values compared with the card / lines
    (never edited here). A value the reader marked unsure gets the amber bar + text (aria-describedby). "✎" once a
    person changed a read value.
--}}
@php($unsure = array_values(array_filter((array) ($invoice->ocr_payload['unsure'] ?? []), 'is_string')))
@php($isUnsure = fn (string ...$paths) => collect($unsure)->contains(fn ($path) => collect($paths)->contains(fn ($prefix) => str_starts_with($path, $prefix))))
@php($input = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary disabled:bg-canvas aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($warnRing = ' border-amber-400 shadow-[inset_3px_0_0_#f59e0b]')
@php($codes = array_column($checks, 'code'))
@php($linesSum = $invoice->items->sum(fn ($item) => (float) $item->line_total))
@php($bankMismatch = in_array('bank_mismatch', $codes, true))
@php($cardAccounts = $invoice->company ? \App\Models\CompanyBankAccount::query()->where('company_id', $invoice->company_id)->get(['account_number', 'mfo']) : collect())
@php($fullBank = $user->hasAnyRole(['admin', 'finance', 'purchase-manager']))
<section class="rounded-[14px] border border-line bg-white" aria-labelledby="si-header-title" data-header>
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
        <h2 id="si-header-title" class="text-[15px] font-bold">{{ __('supplier_invoices.ui.header.title') }}</h2>
        <span class="ml-auto text-[12px] text-ink-soft">
            @if ($invoice->edited_by)<x-crm.badge tone="warn">✎ {{ __('supplier_invoices.ui.header.edited') }}</x-crm.badge>@else<x-crm.badge tone="info">{{ __('supplier_invoices.ui.header.read') }}</x-crm.badge>@endif
        </span>
    </div>
    <div class="grid gap-3 px-4 py-3 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <label for="si-company" class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.supplier') }}</label>
            @if ($editing)
                <select id="si-company" wire:model="header.company_id" class="{{ $input }}{{ $isUnsure('supplier.tax_id', 'supplier.name') ? $warnRing : '' }}" @error('header.company_id') aria-invalid="true" @enderror aria-describedby="si-company-hint{{ $isUnsure('supplier.tax_id', 'supplier.name') ? ' si-company-unsure' : '' }}">
                    <option value="">{{ __('supplier_invoices.ui.header.no_supplier') }}</option>
                    @foreach ($this->suppliers as $supplier)
                        <option value="{{ $supplier->id }}" wire:key="supplier-{{ $supplier->id }}">{{ $supplier->displayName() }}{{ $supplier->tax_id ? ' · '.$supplier->tax_id : '' }}</option>
                    @endforeach
                </select>
            @else
                <p id="si-company" tabindex="-1" class="text-sm font-semibold">{{ $invoice->company?->displayName() ?? __('supplier_invoices.ui.header.no_supplier') }}@if ($invoice->company?->tax_id)<span class="font-normal text-ink-soft"> · {{ __('purchasing.fields.stir') }} {{ $invoice->company->tax_id }}</span>@endif</p>
            @endif
            @if ($isUnsure('supplier.tax_id', 'supplier.name'))<p id="si-company-unsure" class="mt-1 text-[12px] text-warn-fg">⚠ {{ __('supplier_invoices.ui.header.unsure') }}</p>@endif
            <p id="si-company-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.header.on_document', ['name' => $invoice->supplier_name_read ?? '—', 'tax_id' => $invoice->supplier_tax_id ?? '—']) }}
                @if ($invoice->company === null && $user->can('suppliers.manage')) · <a href="{{ route('crm.clients.create', ['as' => 'supplier']) }}" target="_blank" rel="noopener" class="text-primary hover:underline">{{ __('supplier_invoices.ui.header.new_supplier') }}</a>@endif
            </p>
            @error('header.company_id')<p class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="si-number" class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.number') }}</label>
            <input id="si-number" type="text" maxlength="64" wire:model="header.supplier_number" @disabled(! $editing) class="{{ $input }}{{ $isUnsure('invoice.number') ? $warnRing : '' }}" @if ($isUnsure('invoice.number')) aria-describedby="si-number-unsure" @endif>
            @if ($isUnsure('invoice.number'))<p id="si-number-unsure" class="mt-1 text-[12px] text-warn-fg">⚠ {{ __('supplier_invoices.ui.header.unsure') }}</p>@endif
            @error('header.supplier_number')<p class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="si-date" class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.date') }}</label>
            <input id="si-date" type="date" wire:model="header.supplier_date" @disabled(! $editing) class="{{ $input }}{{ $isUnsure('invoice.date') ? $warnRing : '' }}" @if ($isUnsure('invoice.date')) aria-describedby="si-date-unsure" @endif>
            @if ($isUnsure('invoice.date'))<p id="si-date-unsure" class="mt-1 text-[12px] text-warn-fg">⚠ {{ __('supplier_invoices.ui.header.unsure') }}</p>@endif
            @error('header.supplier_date')<p class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="si-currency" class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.currency') }}</label>
            <select id="si-currency" wire:model="header.currency" @disabled(! $editing) class="{{ $input }}">
                @foreach (array_unique(['UZS', 'USD', 'EUR', 'RUB', 'CNY', strtoupper($header['currency'] ?: 'UZS')]) as $code)
                    <option value="{{ $code }}">{{ $code }}</option>
                @endforeach
            </select>
            @error('header.currency')<p class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="si-due" class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.due_date') }}</label>
            <input id="si-due" type="date" wire:model="header.due_date" @disabled(! $editing) class="{{ $input }}">
            @error('header.due_date')<p class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2" id="si-bank" tabindex="-1">
            <span class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.bank') }}</span>
            @if (blank($invoice->supplier_bank_account))
                <p class="text-[13px] text-warn-fg">⚠ {{ __('supplier_invoices.checks.bank_missing') }}</p>
            @else
                @php($shown = fn ($account) => $fullBank ? $account : '••••'.substr((string) $account, -4))
                <p @class(['rounded-lg px-3 py-2 text-[13px]', 'border border-amber-300 bg-warn-bg text-warn-fg' => $bankMismatch, 'bg-canvas' => ! $bankMismatch]) data-bank>
                    {{ __('supplier_invoices.ui.header.bank_document', ['account' => $shown($invoice->supplier_bank_account), 'mfo' => $invoice->supplier_bank_mfo ?? '—']) }}
                    @if ($cardAccounts->isNotEmpty())<br>{{ __('supplier_invoices.ui.header.bank_card', ['accounts' => $cardAccounts->map(fn ($row) => $shown($row->account_number).' · MFO '.($row->mfo ?? '—'))->implode('; ')]) }}@endif
                    <br>{{ $bankMismatch ? '⚠ '.__('supplier_invoices.ui.header.bank_mismatch') : '✓ '.__('supplier_invoices.ui.header.bank_same') }}
                </p>
            @endif
        </div>
        <div class="sm:col-span-2" id="si-totals" tabindex="-1">
            <span class="mb-1 block text-[12.5px] font-semibold">{{ __('supplier_invoices.ui.header.declared_total') }}</span>
            <p @class(['text-[13px]', 'text-warn-fg' => $isUnsure('invoice.total')])>
                {{ $invoice->declared_total === null ? '—' : \App\Services\Documents\OfferDocument::money($invoice->declared_total).' '.($invoice->isUzs() ? __('crm.documents.currency') : $invoice->currency) }}
                · {{ __('supplier_invoices.ui.header.lines_sum', ['sum' => \App\Services\Documents\OfferDocument::money($linesSum)]) }}
                @if ($isUnsure('invoice.total')) · ⚠ {{ __('supplier_invoices.ui.header.unsure') }}@endif
            </p>
        </div>
    </div>
</section>
