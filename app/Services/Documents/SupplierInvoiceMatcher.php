<?php

namespace App\Services\Documents;

use App\Enums\GoodsReceiptStatus;
use App\Enums\MatchState;
use App\Enums\ProductStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierInvoiceCheck;
use App\Enums\SupplierInvoiceLineType;
use App\Enums\SupplierInvoiceParseState;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierProductAlias;
use Illuminate\Support\Collection;

/**
 * Three-way match of a supplier invoice (S13 review §4, user decisions 2026-11-20). Lines match at PO-line level:
 *
 *  - qty ≤ received-not-invoiced (RNI) = accepted on posted receipts − qty on other committed invoices (matched and
 *    later); a prepaid invoice (U1) is matched against the PO alone: qty ≤ ordered − invoiced elsewhere;
 *  - price: line total vs PO line total × qty / PO qty (VAT incl.): more than +tolerance % (setting
 *    supplier_invoices.price_tolerance_pct, default 1) is a mismatch, cheaper passes with a note (U6);
 *  - VAT rate equal to the PO line's; the document's VAT amount within 1 UZS of the recomputed one;
 *  - an expense line matches an approved receipt expense billed by this supplier, same tolerance;
 *  - header: supplier known (by STIR, Part B), number + date, lines, UZS (U8), no duplicate, Σ lines = the document
 *    total (±1 UZS per line), the bank account read from the document on the supplier card.
 *
 * checks() returns every failed check (SupplierInvoiceCheck + params): empty = clean, approvable automatically. The
 * workflow calls it under the PO-line locks.
 */
class SupplierInvoiceMatcher
{
    public const PRICE_TOLERANCE_SETTING = 'supplier_invoices.price_tolerance_pct';

    /**
     * PO statuses a supplier invoice may bill against.
     */
    public const BILLABLE_PO_STATUSES = [
        PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received, PurchaseOrderStatus::Closed,
    ];

    public static function priceTolerancePct(): float
    {
        $value = Setting::lookup(self::PRICE_TOLERANCE_SETTING);

        return is_numeric($value) ? max(0.0, (float) $value) : 1.0;
    }

    /**
     * Accepted qty on posted receipts per PO line (thousandths).
     *
     * @param  list<int>  $poItemIds
     * @return array<int, int>
     */
    public function receivedQuantities(array $poItemIds): array
    {
        if ($poItemIds === []) {
            return [];
        }

        return GoodsReceiptItem::query()
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->whereIn('goods_receipt_items.purchase_order_item_id', $poItemIds)
            ->where('goods_receipts.status', GoodsReceiptStatus::Posted->value)
            ->whereNull('goods_receipts.deleted_at')
            ->groupBy('goods_receipt_items.purchase_order_item_id')
            ->selectRaw('goods_receipt_items.purchase_order_item_id as item_id, SUM(goods_receipt_items.qty_received) as qty')
            ->pluck('qty', 'item_id')
            ->mapWithKeys(fn (mixed $qty, mixed $id): array => [(int) $id => Quantity::milli($qty)])
            ->all();
    }

    /**
     * Qty on committed invoices (matched and later, goods lines) per PO line (thousandths), $exceptInvoiceId left out.
     * $prepaid: null = every invoice, true / false = only prepaid / only normal ones.
     *
     * @param  list<int>  $poItemIds
     * @return array<int, int>
     */
    public function invoicedQuantities(array $poItemIds, ?string $exceptInvoiceId = null, ?bool $prepaid = null): array
    {
        if ($poItemIds === []) {
            return [];
        }

        return SupplierInvoiceItem::query()
            ->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_items.supplier_invoice_id')
            ->whereIn('supplier_invoice_items.purchase_order_item_id', $poItemIds)
            ->where('supplier_invoice_items.line_type', SupplierInvoiceLineType::Goods->value)
            ->whereIn('supplier_invoices.status', array_map(fn ($status) => $status->value, SupplierInvoice::COMMITTED_STATUSES))
            ->whereNull('supplier_invoices.deleted_at')
            ->when($exceptInvoiceId !== null, fn ($query) => $query->where('supplier_invoices.id', '!=', $exceptInvoiceId))
            ->when($prepaid !== null, fn ($query) => $query->where('supplier_invoices.is_prepayment', $prepaid))
            ->groupBy('supplier_invoice_items.purchase_order_item_id')
            ->selectRaw('supplier_invoice_items.purchase_order_item_id as item_id, SUM(supplier_invoice_items.qty) as qty')
            ->pluck('qty', 'item_id')
            ->mapWithKeys(fn (mixed $qty, mixed $id): array => [(int) $id => Quantity::milli($qty)])
            ->all();
    }

    /**
     * Received-not-invoiced per PO line (thousandths, never below 0), the invoice itself left out.
     *
     * @param  list<int>  $poItemIds
     * @return array<int, int>
     */
    public function rni(array $poItemIds, ?string $exceptInvoiceId = null): array
    {
        $received = $this->receivedQuantities($poItemIds);
        $invoiced = $this->invoicedQuantities($poItemIds, $exceptInvoiceId);

        return collect($poItemIds)->mapWithKeys(fn (int $id): array => [$id => max(0, ($received[$id] ?? 0) - ($invoiced[$id] ?? 0))])->all();
    }

    /**
     * Auto path (user, 2026-11-20): links each line still without them to one of our products (SKU, barcode,
     * supplier_ref, then the supplier's dictionary entry; never by name) and to an open PO line of the supplier for that product (the PO named in
     * $purchaseOrderNumber first, then the oldest approved PO with enough RNI, else with some, else the first). Never creates products; a person
     * can change every link. Returns how many lines got a PO line.
     */
    public function suggestLinks(SupplierInvoice $invoice, ?string $purchaseOrderNumber = null): int
    {
        if ($invoice->company_id === null) {
            return 0;
        }

        $invoice->loadMissing('items');
        $linked = 0;
        $taken = [];

        foreach ($invoice->items as $item) {
            if ($item->isExpense()) {
                continue;
            }

            if ($item->product_id === null && ($product = $this->productFor($item, $invoice->company_id)) !== null) {
                $item->forceFill(['product_id' => $product->id, 'sku' => $item->sku ?? $product->sku])->save();
            }

            if ($item->purchase_order_item_id !== null || $item->product_id === null) {
                continue;
            }

            $poItem = $this->poItemFor($invoice, $item, $purchaseOrderNumber, $taken);

            if ($poItem !== null) {
                $item->forceFill(['purchase_order_item_id' => $poItem->id, 'unit' => $poItem->unit ?? $item->unit])->save();
                $taken[$poItem->id] = ($taken[$poItem->id] ?? 0) + Quantity::milli($item->qty);
                $linked++;
            }
        }

        $invoice->unsetRelation('items');

        return $linked;
    }

    /**
     * Every failed check of the invoice (empty = clean). With $write the line match states / issues are stored.
     *
     * @return list<array{code: string}&array<string, mixed>>
     */
    public function checks(SupplierInvoice $invoice, bool $write = false): array
    {
        $invoice->loadMissing(['items.purchaseOrderItem.purchaseOrder', 'items.goodsReceiptExpense.goodsReceipt', 'company']);
        $failed = [];
        $add = function (SupplierInvoiceCheck $check, array $params = []) use (&$failed): void {
            $failed[] = ['code' => $check->value] + $params;
        };

        if ($invoice->parse_state === SupplierInvoiceParseState::Failed) {
            $add(SupplierInvoiceCheck::ParseFailed);
        }

        if (in_array($invoice->parse_state, [SupplierInvoiceParseState::Queued, SupplierInvoiceParseState::Parsing], true)) {
            $add(SupplierInvoiceCheck::BeingRead);
        }

        if ($invoice->parse_state === SupplierInvoiceParseState::NotInvoice) {
            $add(SupplierInvoiceCheck::NotInvoice);
        }

        $unsure = array_values(array_filter((array) ($invoice->ocr_payload['unsure'] ?? []), 'is_string'));

        if ($unsure !== [] && $invoice->parse_state === SupplierInvoiceParseState::Parsed) {
            $add(SupplierInvoiceCheck::UnsureRead, ['fields' => implode(', ', array_slice($unsure, 0, 10))]);
        }

        $company = $invoice->company;

        if ($company === null) {
            $add(SupplierInvoiceCheck::UnknownSupplier, ['tax_id' => $invoice->supplier_tax_id ?? '—']);
        } elseif (! $company->is_supplier) {
            $add(SupplierInvoiceCheck::SupplierNotSupplier, ['supplier' => $company->displayName()]);
        }

        if (blank($invoice->supplier_number)) {
            $add(SupplierInvoiceCheck::MissingNumber);
        }

        if ($invoice->supplier_date === null) {
            $add(SupplierInvoiceCheck::MissingDate);
        }

        if (! $invoice->isUzs()) {
            $add(SupplierInvoiceCheck::ForeignCurrency, ['currency' => strtoupper((string) $invoice->currency)]);
        }

        if (($duplicate = $this->duplicateOf($invoice)) !== null) {
            $add(SupplierInvoiceCheck::Duplicate, ['number' => $duplicate->number]);
        }

        if ($invoice->is_prepayment) {
            $add(SupplierInvoiceCheck::Prepayment);
        }

        if ($invoice->edited_by !== null) {
            $add(SupplierInvoiceCheck::EditedByPerson);
        }

        $items = $invoice->items;

        if ($items->isEmpty()) {
            $add(SupplierInvoiceCheck::NoLines);
        }

        if ($invoice->declared_total !== null && $items->isNotEmpty()) {
            $sum = DocumentTotals::wholeSum((float) $items->sum(fn (SupplierInvoiceItem $item): float => (float) $item->line_total));

            if (abs($sum - (float) $invoice->declared_total) > $items->count()) {
                $add(SupplierInvoiceCheck::TotalsMismatch, ['lines' => OfferDocument::money($sum), 'total' => OfferDocument::money((float) $invoice->declared_total)]);
            }
        }

        foreach ($this->bankChecks($invoice, $company) as $check) {
            $add($check);
        }

        $poItemIds = $items->pluck('purchase_order_item_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $received = $this->receivedQuantities($poItemIds);
        $invoicedElsewhere = $this->invoicedQuantities($poItemIds, $invoice->id);
        $usedHere = [];
        $tolerance = self::priceTolerancePct();

        foreach ($items as $item) {
            $issues = $item->isExpense()
                ? $this->expenseIssues($invoice, $item, $tolerance)
                : $this->goodsIssues($invoice, $item, $received, $invoicedElsewhere, $usedHere, $tolerance);

            foreach ($issues as $issue) {
                if ($issue['code'] !== 'price_below') {
                    $failed[] = $issue;
                }
            }

            if ($write) {
                $item->forceFill(['match_state' => self::stateFor($issues), 'match_issues' => $issues ?: null])->save();
            }
        }

        return $failed;
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     * @return list<array<string, mixed>>
     */
    public static function blocking(array $checks): array
    {
        return array_values(array_filter($checks, fn (array $check): bool => SupplierInvoiceCheck::tryFrom($check['code'])?->blocking() ?? false));
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     * @return list<array<string, mixed>>
     */
    public static function exceptions(array $checks): array
    {
        return array_values(array_filter($checks, fn (array $check): bool => SupplierInvoiceCheck::tryFrom($check['code'])?->exception() ?? false));
    }

    /**
     * The checks as messages for the screen ("Line 2: billed 5, received not invoiced 3").
     *
     * @param  list<array<string, mixed>>  $checks
     * @return list<string>
     */
    public static function messages(array $checks): array
    {
        return array_values(array_map(fn (array $check): string => SupplierInvoiceCheck::tryFrom($check['code'])?->message(collect($check)->except('code')->all()) ?? $check['code'], $checks));
    }

    /**
     * Another non-rejected invoice of the same supplier with the same number in the same year (or the one this was
     * flagged against).
     */
    public function duplicateOf(SupplierInvoice $invoice): ?SupplierInvoice
    {
        if ($invoice->duplicate_of_id !== null) {
            $original = SupplierInvoice::query()->find($invoice->duplicate_of_id);

            if ($original !== null && $original->status->value !== 'rejected') {
                return $original;
            }
        }

        $key = SupplierInvoice::numberKey($invoice->supplier_number);

        if ($invoice->company_id === null || $key === null || $invoice->supplier_date === null) {
            return null;
        }

        return SupplierInvoice::query()
            ->notRejected()
            ->where('company_id', $invoice->company_id)
            ->where('supplier_number_key', $key)
            ->where('supplier_year', $invoice->supplier_date->year)
            ->whereNull('duplicate_of_id')
            ->when($invoice->exists, fn ($query) => $query->whereKeyNot($invoice->getKey()))
            ->orderBy('created_at')
            ->first();
    }

    /**
     * @param  array<int, int>  $received
     * @param  array<int, int>  $invoicedElsewhere
     * @param  array<int, int>  $usedHere  qty of the PO line already taken by earlier lines of this invoice
     * @return list<array<string, mixed>>
     */
    private function goodsIssues(SupplierInvoice $invoice, SupplierInvoiceItem $item, array $received, array $invoicedElsewhere, array &$usedHere, float $tolerance): array
    {
        $line = (int) $item->line_no;
        $poItem = $item->purchaseOrderItem;

        if ($item->product_id === null) {
            return [['code' => SupplierInvoiceCheck::ProductUnlinked->value, 'line' => $line]];
        }

        if ($poItem === null) {
            return [['code' => SupplierInvoiceCheck::LineUnlinked->value, 'line' => $line]];
        }

        $issues = [];
        $po = $poItem->purchaseOrder;

        if ($po === null || $po->company_id !== $invoice->company_id) {
            $issues[] = ['code' => SupplierInvoiceCheck::WrongSupplierPo->value, 'line' => $line, 'po' => $po?->number ?? '—'];
        } elseif (! in_array($po->status, self::BILLABLE_PO_STATUSES, true)) {
            $issues[] = ['code' => SupplierInvoiceCheck::PoNotOpen->value, 'line' => $line, 'po' => $po->number, 'status' => $po->status->label()];
        }

        if ($item->product_id !== null && (int) $item->product_id !== (int) $poItem->product_id) {
            $issues[] = ['code' => SupplierInvoiceCheck::ProductUnknown->value, 'line' => $line];
        }

        $qty = Quantity::milli($item->qty);
        $taken = ($invoicedElsewhere[$poItem->id] ?? 0) + ($usedHere[$poItem->id] ?? 0);
        $usedHere[$poItem->id] = ($usedHere[$poItem->id] ?? 0) + $qty;

        if ($invoice->is_prepayment) {
            $open = max(0, Quantity::milli($poItem->qty) - $taken);

            if ($qty > $open) {
                $issues[] = ['code' => SupplierInvoiceCheck::QtyOverOrdered->value, 'line' => $line, 'qty' => self::qtyText($qty), 'open' => self::qtyText($open)];
            }
        } else {
            $open = max(0, ($received[$poItem->id] ?? 0) - $taken);

            if ($qty > $open) {
                $issues[] = ['code' => SupplierInvoiceCheck::QtyOverReceived->value, 'line' => $line, 'qty' => self::qtyText($qty), 'open' => self::qtyText($open)];
            }
        }

        if (abs((float) $item->vat_rate - (float) $poItem->vat_rate) > 0.001) {
            $issues[] = ['code' => SupplierInvoiceCheck::VatRate->value, 'line' => $line, 'rate' => self::rate($item->vat_rate), 'po_rate' => self::rate($poItem->vat_rate)];
        }

        if ($item->vat_amount_read !== null && abs((float) $item->vat_amount_read - self::vatOf((float) $item->line_total, (float) $item->vat_rate)) > 1) {
            $issues[] = ['code' => SupplierInvoiceCheck::VatAmount->value, 'line' => $line, 'vat' => OfferDocument::money((float) $item->vat_amount_read), 'expected' => OfferDocument::money(self::vatOf((float) $item->line_total, (float) $item->vat_rate))];
        }

        if (Quantity::milli($poItem->qty) > 0) {
            $expected = DocumentTotals::wholeSum((float) $poItem->line_total * $qty / Quantity::milli($poItem->qty));
            $issues = [...$issues, ...self::priceIssues($line, (float) $item->line_total, $expected, $tolerance, SupplierInvoiceCheck::PriceAbove)];
        }

        return $issues;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function expenseIssues(SupplierInvoice $invoice, SupplierInvoiceItem $item, float $tolerance): array
    {
        $line = (int) $item->line_no;
        $expense = $item->goodsReceiptExpense;
        $usable = $expense !== null
            && $expense->cancelled_at === null
            && $expense->goodsReceipt?->status === GoodsReceiptStatus::Posted
            && $invoice->company_id !== null
            && (int) $expense->provider_company_id === (int) $invoice->company_id
            && ! $this->expenseBilledElsewhere($expense, $invoice);

        if (! $usable) {
            return [['code' => SupplierInvoiceCheck::ExpenseUnmatched->value, 'line' => $line]];
        }

        return self::priceIssues($line, (float) $item->line_total, (float) $expense->amount, $tolerance, SupplierInvoiceCheck::ExpenseUnmatched);
    }

    private function expenseBilledElsewhere(GoodsReceiptExpense $expense, SupplierInvoice $invoice): bool
    {
        return SupplierInvoiceItem::query()
            ->where('goods_receipt_expense_id', $expense->id)
            ->where('supplier_invoice_id', '!=', $invoice->id)
            ->whereHas('supplierInvoice', fn ($query) => $query->committed())
            ->exists();
    }

    /**
     * Above +tolerance % = $above; cheaper by more than tolerance % = price_far_below (stops the automatic approval only);
     * cheaper by more than 1 UZS = the price_below note (passes, U6).
     *
     * @return list<array<string, mixed>>
     */
    private static function priceIssues(int $line, float $billed, float $expected, float $tolerance, SupplierInvoiceCheck $above): array
    {
        if ($expected <= 0) {
            return $billed > 0 ? [['code' => $above->value, 'line' => $line, 'pct' => '∞']] : [];
        }

        $pct = ($billed - $expected) / $expected * 100;

        if ($pct > $tolerance + 1e-9) {
            return [['code' => $above->value, 'line' => $line, 'pct' => self::pct($pct), 'expected' => OfferDocument::money($expected)]];
        }

        if ($pct < -$tolerance - 1e-9) {
            return [['code' => SupplierInvoiceCheck::PriceFarBelow->value, 'line' => $line, 'pct' => self::pct($pct), 'expected' => OfferDocument::money($expected)]];
        }

        if ($billed < $expected - 1) {
            return [['code' => 'price_below', 'line' => $line, 'pct' => self::pct($pct), 'expected' => OfferDocument::money($expected)]];
        }

        return [];
    }

    /**
     * @return list<SupplierInvoiceCheck>
     */
    private function bankChecks(SupplierInvoice $invoice, ?Company $company): array
    {
        $account = preg_replace('/\D/', '', (string) $invoice->supplier_bank_account);

        if ($account === '') {
            return [SupplierInvoiceCheck::BankMissing];
        }

        if ($company === null) {
            return [];
        }

        $mfo = preg_replace('/\D/', '', (string) $invoice->supplier_bank_mfo);
        $known = CompanyBankAccount::query()->where('company_id', $company->id)->get(['account_number', 'mfo'])
            ->contains(fn (CompanyBankAccount $row): bool => preg_replace('/\D/', '', (string) $row->account_number) === $account
                && ($mfo === '' || blank($row->mfo) || preg_replace('/\D/', '', (string) $row->mfo) === $mfo));

        return $known ? [] : [SupplierInvoiceCheck::BankMismatch];
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     */
    private static function stateFor(array $issues): MatchState
    {
        $codes = array_column($issues, 'code');

        return match (true) {
            in_array(SupplierInvoiceCheck::ProductUnlinked->value, $codes, true), in_array(SupplierInvoiceCheck::LineUnlinked->value, $codes, true) => MatchState::Unmatched,
            in_array(SupplierInvoiceCheck::VatRate->value, $codes, true), in_array(SupplierInvoiceCheck::VatAmount->value, $codes, true) => MatchState::VatMismatch,
            in_array(SupplierInvoiceCheck::QtyOverReceived->value, $codes, true), in_array(SupplierInvoiceCheck::QtyOverOrdered->value, $codes, true) => MatchState::QtyMismatch,
            in_array(SupplierInvoiceCheck::PriceAbove->value, $codes, true) => MatchState::PriceMismatch,
            in_array(SupplierInvoiceCheck::ExpenseUnmatched->value, $codes, true) => MatchState::ExpenseMismatch,
            in_array(SupplierInvoiceCheck::WrongSupplierPo->value, $codes, true), in_array(SupplierInvoiceCheck::PoNotOpen->value, $codes, true), in_array(SupplierInvoiceCheck::ProductUnknown->value, $codes, true) => MatchState::Unmatched,
            in_array('price_below', $codes, true), in_array(SupplierInvoiceCheck::PriceFarBelow->value, $codes, true) => MatchState::PriceBelow,
            default => MatchState::Matched,
        };
    }

    /**
     * Linking order (user, 2026-11-20): the code on the line as our SKU, then barcode, then supplier_ref, then this
     * supplier's dictionary entry for the line text. Never by name (that is only suggestedProduct()).
     */
    public function productFor(SupplierInvoiceItem $item, ?int $companyId): ?Product
    {
        $code = trim((string) $item->sku);

        if ($code !== '') {
            foreach (['sku', 'barcode', 'supplier_ref'] as $column) {
                $found = Product::query()->whereRaw("upper({$column}) = ?", [mb_strtoupper($code)])->limit(2)->get();

                if ($found->count() === 1) {
                    return $found->first();
                }
            }
        }

        $key = SupplierProductAlias::keyFor(self::lineText($item));

        if ($companyId === null || $key === '') {
            return null;
        }

        // pm, 2026-11-21: an entry pointing to an archived (or deleted) product is no match: the line stays unmatched.
        $product = SupplierProductAlias::query()->where('company_id', $companyId)->where('key', $key)->first()?->product;

        return $product !== null && $product->status !== ProductStatus::Archived ? $product : null;
    }

    /**
     * A product whose name is exactly the line text (case and spaces aside): shown as a suggestion, never linked.
     */
    public function suggestedProduct(SupplierInvoiceItem $item): ?Product
    {
        $name = self::normalisedName(self::lineText($item));

        if ($name === '') {
            return null;
        }

        $found = Product::query()->whereRaw('lower(name) = ?', [$name])->limit(2)->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * The supplier's own wording of a line: as read (OCR), else the name.
     */
    public static function lineText(SupplierInvoiceItem $item): string
    {
        return trim((string) ($item->raw_description ?: $item->name));
    }

    /**
     * @param  array<int, int>  $taken  qty already given to earlier lines of this invoice
     */
    private function poItemFor(SupplierInvoice $invoice, SupplierInvoiceItem $item, ?string $purchaseOrderNumber, array $taken): ?PurchaseOrderItem
    {
        $candidates = PurchaseOrderItem::query()
            ->with('purchaseOrder')
            ->where('product_id', $item->product_id)
            ->whereHas('purchaseOrder', fn ($query) => $query
                ->where('company_id', $invoice->company_id)
                ->whereIn('status', array_map(fn ($status) => $status->value, self::BILLABLE_PO_STATUSES)))
            ->get()
            ->sortBy(fn (PurchaseOrderItem $poItem): string => ($poItem->purchaseOrder->number === $purchaseOrderNumber ? '0' : '1').($poItem->purchaseOrder->approved_at?->format('YmdHis') ?? '9').$poItem->line_no)
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        $ids = $candidates->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $received = $this->receivedQuantities($ids);
        $invoiced = $this->invoicedQuantities($ids, $invoice->id);
        $qty = Quantity::milli($item->qty);
        $open = fn (PurchaseOrderItem $poItem): int => ($invoice->is_prepayment ? Quantity::milli($poItem->qty) : ($received[$poItem->id] ?? 0))
            - ($invoiced[$poItem->id] ?? 0) - ($taken[$poItem->id] ?? 0);

        return $candidates->first(fn (PurchaseOrderItem $poItem): bool => $open($poItem) >= $qty)
            ?? $candidates->first(fn (PurchaseOrderItem $poItem): bool => $open($poItem) > 0)
            // Nothing left to bill: still linked, so the check says "billed more than received" instead of "not linked".
            ?? $candidates->first();
    }

    private static function normalisedName(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }

    public static function vatOf(float $lineTotal, float $rate): float
    {
        return DocumentTotals::line(1, $lineTotal, 0, $rate)['vat_amount'];
    }

    private static function qtyText(int $milli): string
    {
        return rtrim(rtrim(number_format(Quantity::fromMilli($milli), 3, '.', ''), '0'), '.');
    }

    private static function rate(mixed $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 2, '.', ''), '0'), '.').'%';
    }

    private static function pct(float $pct): string
    {
        return ($pct > 0 ? '+' : '').number_format($pct, 1, '.', '').'%';
    }

    /**
     * @param  Collection<int, SupplierInvoiceItem>  $items
     * @return ?string the one PO all goods lines belong to, else null (U2)
     */
    public static function headerPurchaseOrderId(Collection $items): ?string
    {
        $ids = $items->map(fn (SupplierInvoiceItem $item): ?string => $item->purchaseOrderItem?->purchase_order_id)->filter()->unique()->values();

        return $ids->count() === 1 ? $ids->first() : null;
    }
}
