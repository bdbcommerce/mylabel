<?php

namespace App\Services\OneC;

use App\Enums\GoodsReceiptStatus;
use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushSupplierInvoiceToOneC;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\IntegrationLog;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Services\Documents\Quantity;
use App\Services\OneC\Handlers\OutboundPusher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Supplier invoices → 1C (S13 review §2 #11, `.claude/integrations/1c-api.md` §8c): an approved invoice is sent once,
 * key supplier_invoice:{id}, never updated; payments, reopen and reject are never sent (needsManualOneCCancel()
 * reminds staff). It waits for its POs and their posted receipts in 1C ("Waiting for the receipt in 1C", never
 * flagged): the push sends those first. "1C problem" from the FIRST failure; back-off 1 → 5 → 15 → 60 min through the
 * every-minute "Supplier invoices → 1C" run. Never sent: notes, OCR data, Telegram ids, review / override reasons.
 * Not configured: invoices quietly stay waiting.
 */
class SupplierInvoiceSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::SupplierInvoices->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<SupplierInvoice>
     */
    public static function dueQuery(): Builder
    {
        return SupplierInvoice::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->whereIn('status', array_map(fn ($status) => $status->value, [...SupplierInvoice::PAYABLE_STATUSES, SupplierInvoiceStatus::Paid]))
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsynced invoice is due right away.
     */
    public static function retryAllNow(): int
    {
        return SupplierInvoice::query()->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])->toBase()->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A just-approved invoice (inside its transaction): queued for 1C.
     */
    public function markApproved(SupplierInvoice $invoice): void
    {
        if (filled($invoice->external_1c_id)) {
            return;
        }

        $invoice->forceFill(['sync_state' => SyncState::Pending, 'sync_attempts' => 0, 'sync_next_attempt_at' => now()])->save();

        if (self::isConfigured()) {
            PushSupplierInvoiceToOneC::dispatch($invoice->id)->afterCommit();
        }
    }

    /**
     * Reopened or rejected: a push still waiting is dropped; one 1C already has stays synced (manual cancel reminder).
     */
    public function forget(SupplierInvoice $invoice): void
    {
        if (blank($invoice->external_1c_id)) {
            $invoice->forceFill(['sync_state' => null, 'sync_attempts' => 0, 'sync_next_attempt_at' => null]);
        }
    }

    /**
     * Posted receipts with accepted goods on the invoice's POs, those POs, and the receipt expenses its expense lines
     * bill, that 1C doesn't have yet.
     *
     * @return array{expenses: Collection<int, GoodsReceiptExpense>, purchase_orders: Collection<int, PurchaseOrder>, receipts: Collection<int, GoodsReceipt>}
     */
    public static function missingInOneC(SupplierInvoice $invoice): array
    {
        $poIds = SupplierInvoiceItem::query()->where('supplier_invoice_id', $invoice->id)
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'supplier_invoice_items.purchase_order_item_id')
            ->distinct()->pluck('purchase_order_items.purchase_order_id');

        $expenseIds = SupplierInvoiceItem::query()->where('supplier_invoice_id', $invoice->id)->whereNotNull('goods_receipt_expense_id')->pluck('goods_receipt_expense_id');

        return [
            'expenses' => GoodsReceiptExpense::query()->whereKey($expenseIds)->whereNull('external_1c_id')->get(),
            'purchase_orders' => PurchaseOrder::query()->whereKey($poIds)->whereNull('external_1c_id')->get(),
            'receipts' => GoodsReceipt::query()->whereIn('purchase_order_id', $poIds)
                ->where('status', GoodsReceiptStatus::Posted->value)->whereNull('external_1c_id')
                ->whereHas('items', fn ($query) => $query->where('qty_received', '>', 0))->get(),
        ];
    }

    /**
     * Queued but a PO or receipt isn't in 1C yet: "Waiting for the receipt in 1C", never a problem.
     */
    public static function awaitsReceiptsInOneC(SupplierInvoice $invoice): bool
    {
        if ($invoice->sync_state !== SyncState::Pending) {
            return false;
        }

        return self::nothingMissing(self::missingInOneC($invoice)) === false;
    }

    /**
     * Send the invoice. Returns 'created' | 'skipped' (nothing to do, or still waiting for its PO / receipts in 1C).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $invoiceId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $invoice = SupplierInvoice::query()->with(['company' => fn ($query) => $query->withTrashed(), 'items.product', 'items.purchaseOrderItem.purchaseOrder', 'items.goodsReceiptExpense'])->find($invoiceId);

        if ($invoice === null || ! self::isConfigured() || ! in_array($invoice->status, [...SupplierInvoice::PAYABLE_STATUSES, SupplierInvoiceStatus::Paid], true)
            || $invoice->sync_state === null || $invoice->sync_state === SyncState::Synced || filled($invoice->external_1c_id)) {
            return 'skipped';
        }

        if (! $this->pushPrerequisites($invoice, $trigger)) {
            $this->markWaiting($invoice);

            return 'skipped';
        }

        $endpoint = OneCSyncType::SupplierInvoices->endpoint();
        $key = "supplier_invoice:{$invoice->id}";
        $payload = self::payload($invoice->fresh(['company' => fn ($query) => $query->withTrashed(), 'items.product', 'items.purchaseOrderItem.purchaseOrder', 'items.goodsReceiptExpense']), $endpoint);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'supplier_invoices.push',
            'entity_type' => $invoice->getMorphClass(),
            'entity_id' => $invoice->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'number' => $invoice->number],
            'error' => null,
            'http_status' => null,
        ])->save();

        try {
            $header = config('one_c.idempotency_header');
            $response = $this->client->send((string) $endpoint['method'], (string) $endpoint['path'], (array) ($endpoint['query'] ?? []), $payload, filled($header) ? [(string) $header => $key] : []);
            $newId = data_get($response, $endpoint['response_id_path'] ?? 'id');

            if (blank($newId) || ! is_scalar($newId)) {
                throw new OneCException(__('crm.sync.errors.no_id_returned'), 422);
            }

            $number = data_get($response, $endpoint['response_number_path'] ?? 'number');
        } catch (OneCException $exception) {
            $this->markFailed($invoice);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        SupplierInvoice::query()->whereKey($invoice->id)->toBase()->update([
            'external_1c_id' => (string) $newId,
            'external_1c_number' => filled($number) && is_scalar($number) ? (string) $number : null,
            'sync_state' => SyncState::Synced->value,
            'synced_at' => now(),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);
        $log->update(['status' => IntegrationLogStatus::Success, 'response' => ['external_1c_id' => (string) $newId], 'records_created' => 1, 'finished_at' => now()]);

        return 'created';
    }

    /**
     * The invoice as sent to 1C: our number, the supplier's number + date, supplier, POs and receipts by 1C id,
     * prepayment flag, currency, totals; lines with product, qty, VAT-inclusive price, VAT rate and amount, and their
     * PO (goods) or receipt expense (expense lines). Renamed through the endpoint's fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(SupplierInvoice $invoice, array $endpoint): array
    {
        $poIds = $invoice->items->map(fn (SupplierInvoiceItem $item): ?string => $item->purchaseOrderItem?->purchase_order_id)->filter()->unique()->values();
        $purchaseOrders = PurchaseOrder::query()->whereKey($poIds)->get();
        $receipts = GoodsReceipt::query()->whereIn('purchase_order_id', $poIds)->where('status', GoodsReceiptStatus::Posted->value)->whereNotNull('external_1c_id')->pluck('external_1c_id');

        $header = [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'supplier_number' => $invoice->supplier_number,
            'supplier_date' => self::date($invoice->supplier_date),
            'due_date' => self::date($invoice->due_date),
            'company_external_id' => $invoice->company?->external_1c_id,
            'company_tax_id' => $invoice->company?->tax_id,
            'purchase_order_external_ids' => $purchaseOrders->pluck('external_1c_id')->filter()->values()->all(),
            'purchase_order_numbers' => $purchaseOrders->pluck('number')->values()->all(),
            'goods_receipt_external_ids' => $receipts->values()->all(),
            'is_prepayment' => (bool) $invoice->is_prepayment,
            'currency' => $invoice->currency ?? 'UZS',
            'total' => (float) $invoice->total,
            'vat_total' => (float) $invoice->vat_total,
        ];

        $lines = $invoice->items
            ->filter(fn (SupplierInvoiceItem $item): bool => Quantity::milli($item->qty) > 0)
            ->map(fn (SupplierInvoiceItem $item): array => OutboundPusher::mapOut([
                'line_no' => (int) $item->line_no,
                'line_type' => $item->line_type->value,
                'product_external_id' => $item->product?->external_1c_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => $item->unit,
                'qty' => (float) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'vat_rate' => (float) $item->vat_rate,
                'line_total' => (float) $item->line_total,
                'vat_amount' => (float) $item->vat_amount,
                'purchase_order_external_id' => $item->purchaseOrderItem?->purchaseOrder?->external_1c_id,
                'goods_receipt_expense_external_id' => $item->goodsReceiptExpense?->external_1c_id,
            ], (array) ($endpoint['line_fields'] ?? [])))
            ->values()->all();

        $mapped = OutboundPusher::mapOut($header, (array) ($endpoint['fields'] ?? []));
        $mapped[$endpoint['lines_key'] ?? 'lines'] = $lines;

        return $mapped;
    }

    /**
     * Push what 1C is missing (POs, then their receipts) when those lines are configured. True when nothing is missing.
     */
    private function pushPrerequisites(SupplierInvoice $invoice, SyncTrigger $trigger): bool
    {
        $missing = self::missingInOneC($invoice);

        if (self::nothingMissing($missing)) {
            return true;
        }

        foreach ($missing['purchase_orders'] as $purchaseOrder) {
            if (PurchaseOrderSync::isConfigured()) {
                try {
                    app(PurchaseOrderSync::class)->push($purchaseOrder->id, $trigger);
                } catch (OneCException) {
                    // Recorded on the PO; the invoice keeps waiting.
                }
            }
        }

        foreach ($missing['receipts'] as $receipt) {
            if (GoodsReceiptSync::isConfigured()) {
                try {
                    app(GoodsReceiptSync::class)->push($receipt->id, $trigger);
                } catch (OneCException) {
                    // Recorded on the receipt; the invoice keeps waiting.
                }
            }
        }

        foreach ($missing['expenses'] as $expense) {
            if (GoodsReceiptExpenseSync::isConfigured()) {
                try {
                    app(GoodsReceiptExpenseSync::class)->push($expense->id, $trigger);
                } catch (OneCException) {
                    // Recorded on the expense; the invoice keeps waiting.
                }
            }
        }

        return self::nothingMissing(self::missingInOneC($invoice));
    }

    /**
     * @param  array<string, Collection<int, mixed>>  $missing
     */
    private static function nothingMissing(array $missing): bool
    {
        return collect($missing)->every(fn (Collection $rows): bool => $rows->isEmpty());
    }

    private static function date(?CarbonInterface $at): ?string
    {
        return $at?->format((string) config('one_c.date_format'));
    }

    private function markWaiting(SupplierInvoice $invoice): void
    {
        SupplierInvoice::query()->whereKey($invoice->id)->toBase()->update([
            'sync_attempts' => DB::raw('sync_attempts + 1'),
            'sync_next_attempt_at' => now()->addMinutes(GoodsReceiptSync::delay((int) $invoice->sync_attempts + 1)),
        ]);
    }

    private function markFailed(SupplierInvoice $invoice): void
    {
        $attempts = (int) SupplierInvoice::query()->whereKey($invoice->id)->value('sync_attempts') + 1;

        SupplierInvoice::query()->whereKey($invoice->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(GoodsReceiptSync::delay($attempts)),
            'sync_state' => SyncState::Failed->value,
        ]);
    }
}
