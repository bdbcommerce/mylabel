{{--
    The expense dialog (S12 spec §3.6, Q3; bottom sheet below 640px): type (+ text for other), amount incl. VAT (whole
    sums), VAT 12 % or 0 % (B1) with the import-VAT hint, provider = CRM company (transport / other / supplier; blocked
    marked) or a free-text name, document no. + date, split method (weight disabled with the products that lack a
    weight; by hand = one incl.-VAT share per accepted line with a live sum). The server validates and splits.
--}}
@php($missingWeights = $this->missingWeights())
@php($acceptedLines = $receipt->items->filter(fn ($item) => (float) $item->qty_received > 0)->sortBy('line_no'))
@php($sharesSum = collect($expense['manual_shares'])->sum(fn ($share) => (int) preg_replace('/\D+/', '', (string) $share)))
@php($amountValue = (int) preg_replace('/\D+/', '', (string) $expense['amount']))
<div class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center sm:p-4" x-data x-on:keydown.escape.stop="$wire.closeExpense()" data-expense-dialog>
    <div class="absolute inset-0 bg-ink/45" aria-hidden="true"></div>
    <form wire:submit="saveExpense" role="dialog" aria-modal="true" aria-labelledby="expense-title" x-trap.inert.noscroll="true" novalidate
          class="relative flex max-h-[92dvh] w-full flex-col overflow-y-auto rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-[560px] sm:rounded-2xl">
        <h2 id="expense-title" class="text-[17px] font-bold">{{ $expenseId ? __('purchasing.gr.edit_expense') : __('purchasing.gr.add_expense') }}</h2>
        @error('expense')<p class="mt-2 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-sm text-bad-fg" role="alert" tabindex="-1" x-init="$nextTick(() => $el.focus())" data-expense-error>{{ $message }}</p>@enderror

        <fieldset class="mt-3">
            <legend class="mb-1 text-[13px] font-semibold">{{ __('purchasing.gr.expense_type') }}</legend>
            <div class="flex flex-wrap gap-1.5">
                @foreach (\App\Enums\GoodsReceiptExpenseType::cases() as $type)
                    <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border border-line px-3 text-[13px] has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                        <input type="radio" value="{{ $type->value }}" wire:model.live="expense.type" class="accent-primary"> {{ $type->label() }}
                    </label>
                @endforeach
            </div>
            @if ($expense['type'] === 'other')
                <input id="expense-type-text" type="text" wire:model="expense.type_text" maxlength="255" @error('expense.type_text') aria-invalid="true" aria-describedby="expense-type-text-error" @enderror aria-label="{{ __('purchasing.gr.expense_type_text') }}" placeholder="{{ __('purchasing.gr.expense_type_text') }}" class="{{ $inputClass }} mt-2">
                @error('expense.type_text')<p id="expense-type-text-error" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
            @endif
        </fieldset>

        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <div>
                <label for="expense-amount" class="mb-1 block text-[13px] font-semibold">{{ __('purchasing.gr.amount_incl_vat') }}</label>
                <input id="expense-amount" type="text" inputmode="numeric" wire:model.live.debounce.400ms="expense.amount" class="{{ $inputClass }} text-right tabular-nums" @error('expense.amount') aria-invalid="true" aria-describedby="expense-amount-error" @enderror>
                @error('expense.amount')<p id="expense-amount-error" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="expense-vat" class="mb-1 block text-[13px] font-semibold">{{ __('purchasing.fields.vat') }}</label>
                <select id="expense-vat" wire:model.live="expense.vat_rate" class="{{ $inputClass }} cursor-pointer" aria-describedby="expense-vat-hint">
                    @foreach (config('crm.purchase_orders.expense_vat_rates') as $rate)<option value="{{ $rate }}">{{ $rate }}%</option>@endforeach
                </select>
                @php($vat = $amountValue > 0 ? \App\Services\Documents\DocumentTotals::line(1, $amountValue, 0, (float) $expense['vat_rate'])['vat_amount'] : 0)
                <p id="expense-vat-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('purchasing.gr.vat_live', ['vat' => \App\Services\Documents\OfferDocument::money($vat), 'net' => \App\Services\Documents\OfferDocument::money($amountValue - $vat)]) }} {{ __('purchasing.gr.import_vat_hint') }}</p>
            </div>
        </div>

        <fieldset class="mt-3">
            <legend class="mb-1 text-[13px] font-semibold">{{ __('purchasing.gr.provider') }}</legend>
            <div class="mb-2 inline-flex rounded-[9px] border border-line p-0.5">
                @foreach (['company' => __('purchasing.gr.provider_company'), 'name' => __('purchasing.gr.provider_name')] as $mode => $label)
                    <label class="inline-flex min-h-11 cursor-pointer items-center rounded-[7px] px-3 text-[13px] has-[:checked]:bg-primary-light has-[:checked]:font-semibold has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-primary sm:min-h-9">
                        <input type="radio" value="{{ $mode }}" wire:model.live="expense.provider_mode" class="sr-only"> {{ $label }}
                    </label>
                @endforeach
            </div>
            @if ($expense['provider_mode'] === 'company')
                <select id="expense-provider" wire:model.live="expense.provider_company_id" aria-label="{{ __('purchasing.gr.provider_company') }}" @error('expense.provider') aria-invalid="true" aria-describedby="expense-provider-error" @enderror class="{{ $inputClass }} cursor-pointer" data-provider-select>
                    <option value="">—</option>
                    @foreach ($this->providers as $company)
                        <option value="{{ $company->id }}">{{ $company->displayName() }}@if ($company->status === $blockedStatus) · {{ __('purchasing.create.blocked') }}@endif @if (blank($company->external_1c_id)) · {{ __('purchasing.gr.not_in_1c') }}@endif</option>
                    @endforeach
                </select>
                @php($picked = $this->providers->firstWhere('id', (int) $expense['provider_company_id']))
                @if ($picked?->status === $blockedStatus)<p class="mt-1 text-[12.5px] font-semibold text-warn-fg">{{ __('goods_receipts.warnings.provider_blocked', ['name' => $picked->displayName()]) }}</p>@endif
                @if ($picked && blank($picked->external_1c_id))<p class="mt-1 text-[12.5px] text-ink-soft">{{ __('goods_receipts.warnings.provider_not_in_1c', ['name' => $picked->displayName()]) }}</p>@endif
            @else
                <input id="expense-provider" type="text" wire:model="expense.provider_name" maxlength="255" aria-label="{{ __('purchasing.gr.provider_name') }}" class="{{ $inputClass }}" @error('expense.provider') aria-invalid="true" aria-describedby="expense-provider-error" @enderror>
            @endif
                @error('expense.provider')<p id="expense-provider-error" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
        </fieldset>

        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <div><label for="expense-doc" class="mb-1 block text-[13px] font-semibold">{{ __('purchasing.gr.document_number') }}</label><input id="expense-doc" type="text" maxlength="64" wire:model="expense.document_number" class="{{ $inputClass }}"></div>
            <div><label for="expense-date" class="mb-1 block text-[13px] font-semibold">{{ __('purchasing.gr.document_date') }}</label><input id="expense-date" type="date" max="{{ today()->toDateString() }}" wire:model="expense.document_date" class="{{ $inputClass }}" @error('expense.document_date') aria-invalid="true" aria-describedby="expense-date-error" @enderror>
                @error('expense.document_date')<p id="expense-date-error" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror</div>
        </div>

        <fieldset class="mt-3">
            <legend class="mb-1 text-[13px] font-semibold">{{ __('purchasing.gr.method') }}</legend>
            <div class="grid gap-1.5 sm:grid-cols-2">
                @foreach (\App\Enums\ExpenseAllocationMethod::cases() as $method)
                    @php($disabled = $method === \App\Enums\ExpenseAllocationMethod::Weight && $missingWeights !== [])
                    <label @class(['flex min-h-11 items-center gap-2 rounded-[9px] border border-line px-3 text-[13px] has-[:checked]:border-primary has-[:checked]:bg-primary-light', 'cursor-pointer' => ! $disabled, 'cursor-not-allowed opacity-60' => $disabled])>
                        <input type="radio" value="{{ $method->value }}" wire:model.live="expense.allocation_method" class="accent-primary" @disabled($disabled) @if ($disabled) aria-describedby="weight-missing" @endif> {{ $method->label() }}
                    </label>
                @endforeach
            </div>
            @if ($missingWeights !== [])
                <p id="weight-missing" class="mt-1 text-[12.5px] text-ink-soft" data-weight-missing>{{ __('purchasing.gr.weight_missing', ['products' => implode(', ', $missingWeights)]) }}</p>
            @endif
        </fieldset>

        @if ($expense['allocation_method'] === 'manual')
            <div class="mt-3 rounded-[11px] border border-line" data-manual-shares>
                @foreach ($acceptedLines as $item)
                    <div class="flex items-center justify-between gap-3 border-b border-line px-3 py-2 last:border-b-0">
                        <label for="share-{{ $item->id }}" class="min-w-0 text-[13px]">{{ $item->line_no }}. {{ $this->poItems[$item->purchase_order_item_id]?->name }}</label>
                        <input id="share-{{ $item->id }}" type="text" inputmode="numeric" wire:model.live.debounce.400ms="expense.manual_shares.{{ $item->purchase_order_item_id }}" class="{{ $inputClass }} max-w-40 text-right tabular-nums">
                    </div>
                @endforeach
                <p @class(['px-3 py-2 text-[12.5px] font-semibold', 'text-ok-fg' => $sharesSum === $amountValue && $amountValue > 0, 'text-bad-fg' => $sharesSum !== $amountValue]) aria-live="polite" data-shares-sum>
                    {{ __(match (true) { $sharesSum === $amountValue => 'purchasing.gr.shares_equal', $sharesSum < $amountValue => 'purchasing.gr.shares_short', default => 'purchasing.gr.shares_over' }, ['sum' => \App\Services\Documents\OfferDocument::money($sharesSum), 'amount' => \App\Services\Documents\OfferDocument::money($amountValue), 'left' => \App\Services\Documents\OfferDocument::money(abs($amountValue - $sharesSum))]) }}
                    @error('expense.manual_shares')<span class="block">{{ $message }}</span>@enderror
                </p>
            </div>
        @endif

        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="closeExpense" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg">{{ __('crm.confirm.cancel') }}</button>
            <button type="submit" wire:loading.attr="disabled" @disabled($expense['allocation_method'] === 'manual' && $sharesSum !== $amountValue)
                    class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60" data-action="save-expense">{{ __('purchasing.actions.save') }}</button>
        </div>
    </form>
</div>
