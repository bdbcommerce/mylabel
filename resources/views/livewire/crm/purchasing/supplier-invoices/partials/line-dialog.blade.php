{{--
    The line dialog (spec §3.2, addendum §9.5; bottom sheet below 640px): the values as read; type goods / expense;
    goods: product combobox (3 characters, 20 results, archived listed disabled, the suggestion as a button) with
    "Lugʻatga saqlash" (on by default, hidden without a supplier), then the
    PO line (this supplier's open PO lines, grouped by PO, with not-invoiced qty); expense: an approved receipt expense;
    qty, line total incl. VAT, VAT rate. "Qoʻllash" is the one commit (design review M1): values into the page, and with
    another product the page is saved and the line linked (Show::applyLine).
--}}
@php($item = $invoice->items->firstWhere('line_no', $draft['line_no'] ?? 0))
@php($suggestion = $item && ($draft['line_type'] ?? 'goods') === 'goods' && ! $draft['product_id'] ? app(\App\Services\Documents\SupplierInvoiceMatcher::class)->suggestedProduct($item) : null)
@php($input = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($picked = $productId ? \App\Models\Product::withTrashed()->find($productId) : null)
@php($elsewhere = $this->sameTextElsewhere())
@php($poGroups = collect($this->poLines)->filter(fn ($po) => ! $productId || $po['product_id'] === $productId || (string) $po['id'] === (string) ($draft['purchase_order_item_id'] ?? ''))->groupBy('po'))
@php($qtyText = fn ($value) => \App\Services\Documents\OfferDocument::quantity($value))
<div class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center sm:p-4" x-data x-on:keydown.escape.stop="$wire.closeLine()" data-line-dialog>
    <div class="absolute inset-0 bg-ink/45" aria-hidden="true" wire:click="closeLine"></div>
    <form wire:submit="applyLine" role="dialog" aria-modal="true" aria-labelledby="si-line-title" x-trap.inert.noscroll="true" novalidate
          class="relative flex max-h-[92dvh] w-full flex-col overflow-y-auto rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-[600px] sm:rounded-2xl">
        <div class="flex items-center gap-2">
            <h2 id="si-line-title" class="text-[17px] font-bold">{{ __('supplier_invoices.ui.line.title', ['line' => $draft['line_no']]) }}</h2>
            <button type="button" wire:click="closeLine" class="ml-auto inline-flex size-11 cursor-pointer items-center justify-center rounded-[9px] hover:bg-muted-bg" aria-label="{{ __('crm.confirm.cancel') }}">✕</button>
        </div>
        <p class="mt-1 rounded-lg bg-canvas px-3 py-2 text-[13px] [overflow-wrap:anywhere]">{{ __('supplier_invoices.ui.line.on_document') }} «{{ $draft['raw_description'] ?: $draft['name'] }}» · {{ $qtyText($draft['qty']) }} {{ $draft['unit'] }} · {{ \App\Services\Documents\OfferDocument::money($draft['line_total']) }}</p>

        <fieldset class="mt-3">
            <legend class="mb-1 text-[13px] font-semibold">{{ __('supplier_invoices.ui.line.type') }}</legend>
            <div class="flex flex-wrap gap-1.5">
                @foreach (\App\Enums\SupplierInvoiceLineType::cases() as $type)
                    <label class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border border-line px-3 text-[13px] has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                        <input type="radio" value="{{ $type->value }}" wire:model.live="draft.line_type" class="accent-primary"> {{ $type->label() }}
                    </label>
                @endforeach
            </div>
        </fieldset>

        @if ($draft['line_type'] === 'goods')
            <div class="mt-3 rounded-[11px] border border-line p-3" data-product-picker>
                <label for="si-product-search" class="mb-1 block text-[13px] font-semibold">{{ __('supplier_invoices.ui.line.product') }}</label>
                @if ($picked)
                    <p class="mb-2 text-[13px]" data-picked>{{ $picked->name }} · <span class="font-mono">{{ $picked->sku }}</span></p>
                @endif
                @if ($suggestion && ! $picked)
                    <button type="button" wire:click="useSuggestion({{ $suggestion->id }})" class="mb-2 inline-flex min-h-11 cursor-pointer items-center rounded-full border border-dashed border-primary px-3 text-[12.5px] font-semibold text-primary sm:min-h-8" data-suggestion>
                        {{ __('supplier_invoices.ui.line.suggestion', ['product' => $suggestion->name, 'sku' => $suggestion->sku]) }}
                    </button>
                @endif
                <input id="si-product-search" type="search" wire:model.live.debounce.250ms="productSearch" autocomplete="off" class="{{ $input }}" placeholder="{{ __('supplier_invoices.ui.line.product_search') }}" aria-describedby="si-product-hint">
                <p id="si-product-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.line.product_hint') }}</p>
                @if ($this->productResults->isNotEmpty())
                    <ul class="mt-2 max-h-48 divide-y divide-line overflow-y-auto rounded-lg border border-line" role="listbox" aria-label="{{ __('supplier_invoices.ui.line.product') }}">
                        @foreach ($this->productResults as $result)
                            @php($archived = $result->status === \App\Enums\ProductStatus::Archived)
                            <li role="option" aria-selected="{{ $productId === $result->id ? 'true' : 'false' }}" @if ($archived) aria-disabled="true" @endif wire:key="product-result-{{ $result->id }}">
                                <button type="button" @if (! $archived) wire:click="useSuggestion({{ $result->id }})" @endif @disabled($archived)
                                        class="flex min-h-11 w-full cursor-pointer items-center gap-2 px-3 text-left text-[13px] hover:bg-muted-bg disabled:cursor-not-allowed disabled:text-ink-soft sm:min-h-9">
                                    <span class="min-w-0 flex-1 truncate">{{ $result->name }}</span><span class="font-mono text-[12px] text-ink-soft">{{ $result->sku }}</span>
                                    @if ($archived)<x-crm.badge tone="muted">{{ __('supplier_invoices.ui.archived') }}</x-crm.badge>@endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($invoice->company_id !== null)
                    <label class="mt-2 flex min-h-11 cursor-pointer items-start gap-2 text-[13px]">
                        <input type="checkbox" wire:model="remember" class="mt-0.5 size-4 accent-primary" data-remember>
                        <span>{{ __('supplier_invoices.ui.line.remember', ['text' => $draft['raw_description'] ?: $draft['name']]) }}@if ($elsewhere > 0)<span class="block text-ink-soft">{{ trans_choice('supplier_invoices.ui.line.remember_elsewhere', $elsewhere, ['count' => $elsewhere]) }}</span>@endif</span>
                    </label>
                @endif
                @error('draft.product')<p class="mt-1 text-[12px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                <p class="mt-2 text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.line.link_hint') }}</p>
            </div>

            <label for="si-po-line" class="mt-3 mb-1 block text-[13px] font-semibold">{{ __('supplier_invoices.ui.line.po_line') }}</label>
            <select id="si-po-line" wire:model="draft.purchase_order_item_id" class="{{ $input }}" aria-describedby="si-po-line-hint">
                <option value="">{{ __('supplier_invoices.ui.line.no_po_line') }}</option>
                @foreach ($poGroups as $number => $group)
                    <optgroup label="{{ $number }}">
                        @foreach ($group as $po)
                            <option value="{{ $po['id'] }}" wire:key="po-line-{{ $po['id'] }}">{{ $po['po'] }} · {{ $po['line_no'] }} · {{ $po['name'] }} · {{ __('supplier_invoices.ui.lines.rni', ['qty' => $qtyText($po['rni'])]) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <p id="si-po-line-hint" class="mt-1 text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.line.po_line_hint') }}</p>
        @else
            <label for="si-expense" class="mt-3 mb-1 block text-[13px] font-semibold">{{ __('supplier_invoices.ui.line.expense') }}</label>
            <select id="si-expense" wire:model="draft.goods_receipt_expense_id" class="{{ $input }}">
                <option value="">{{ __('supplier_invoices.ui.lines.no_expense') }}</option>
                @foreach ($this->expenses as $expense)
                    <option value="{{ $expense->id }}" wire:key="expense-{{ $expense->id }}">{{ $expense->goodsReceipt?->number }} · {{ $expense->type->label() }} · {{ \App\Services\Documents\OfferDocument::money($expense->amount) }}</option>
                @endforeach
            </select>
        @endif

        <div class="mt-3 grid gap-3 sm:grid-cols-3">
            @foreach (['qty' => 'decimal', 'line_total' => 'numeric', 'vat_rate' => 'decimal'] as $field => $mode)
                <div>
                    <label for="si-draft-{{ $field }}" class="mb-1 block text-[13px] font-semibold">{{ __("supplier_invoices.ui.line.{$field}") }}</label>
                    <input id="si-draft-{{ $field }}" type="text" inputmode="{{ $mode }}" wire:model="draft.{{ $field }}" class="{{ $input }}" @error("draft.{$field}") aria-invalid="true" aria-describedby="si-draft-{{ $field }}-error" @enderror>
                    @error("draft.{$field}")<p id="si-draft-{{ $field }}-error" class="mt-1 text-[12px] font-semibold text-bad-fg">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>

        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="closeLine" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg">{{ __('crm.confirm.cancel') }}</button>
            <button type="submit" wire:loading.attr="disabled" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark" data-action="apply-line">{{ __('supplier_invoices.ui.line.apply') }}</button>
        </div>
    </form>
</div>
