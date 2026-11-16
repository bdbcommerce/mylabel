<?php

namespace App\Services\OneC;

use App\Enums\GoodsReceiptStatus;
use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushGoodsReceiptToOneC;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\IntegrationLog;
use App\Services\Documents\Quantity;
use App\Services\OneC\Handlers\OutboundPusher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Goods receipts → 1C (S12 G30, C6; addendum §6; `.claude/integrations/1c-api.md` §8): an approved (posted) receipt
 * with accepted goods is sent once ("Поступление товаров"), key goods_receipt:{id}, never updated; a cancellation is
 * never sent (needsManualOneCCancel() reminds staff). It waits for its PO's 1C id ("Waiting for the PO in 1C", never
 * flagged): the push sends the PO first. "1C problem" from the FIRST failure; back-off 1 → 5 → 15 → 60 min through
 * the every-minute "Goods receipts → 1C" run. Never sent: rejected qty, notes, condition. Once 1C has the receipt its
 * expenses follow (GoodsReceiptExpenseSync). Not configured: receipts quietly stay waiting.
 */
class GoodsReceiptSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::GoodsReceipts->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists() || GoodsReceiptExpenseSync::dueQuery()->exists();
    }

    /**
     * @return Builder<GoodsReceipt>
     */
    public static function dueQuery(): Builder
    {
        return GoodsReceipt::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where('status', GoodsReceiptStatus::Posted->value)
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsynced receipt and expense is due right away.
     */
    public static function retryAllNow(): int
    {
        return GoodsReceipt::query()->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])->toBase()->update(['sync_next_attempt_at' => now()])
            + GoodsReceiptExpenseSync::retryAllNow();
    }

    /**
     * A just-approved receipt (inside its transaction): queued when anything was accepted, else never sent.
     */
    public function markApproved(GoodsReceipt $receipt, bool $accepted): void
    {
        $receipt->forceFill([
            'sync_state' => $accepted ? SyncState::Pending : null,
            'sync_attempts' => 0,
            'sync_next_attempt_at' => $accepted ? now() : null,
        ])->save();

        if ($accepted && self::isConfigured()) {
            PushGoodsReceiptToOneC::dispatch($receipt->id)->afterCommit();
        }
    }

    /**
     * The PO now has its 1C id: its waiting receipts are due right away.
     */
    public function purchaseOrderReady(string $purchaseOrderId): void
    {
        $ids = GoodsReceipt::query()->where('purchase_order_id', $purchaseOrderId)->where('sync_state', SyncState::Pending->value)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        GoodsReceipt::whereKey($ids)->toBase()->update(['sync_attempts' => 0, 'sync_next_attempt_at' => now()]);

        if (self::isConfigured()) {
            $ids->each(fn (string $id) => PushGoodsReceiptToOneC::dispatch($id)->afterCommit());
        }
    }

    /**
     * Send the receipt. Returns 'created' | 'skipped' (nothing to do, or still waiting for its PO in 1C).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $receiptId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $receipt = GoodsReceipt::query()->with(['purchaseOrder', 'company' => fn ($query) => $query->withTrashed(), 'warehouse', 'items.purchaseOrderItem', 'items.product'])->find($receiptId);

        if ($receipt === null || ! self::isConfigured() || ! $receipt->isPosted() || $receipt->sync_state === null || $receipt->sync_state === SyncState::Synced || filled($receipt->external_1c_id)) {
            return 'skipped';
        }

        if (blank($receipt->purchaseOrder?->external_1c_id)) {
            $this->pushPurchaseOrderFirst($receipt, $trigger);

            if (blank($receipt->purchaseOrder?->external_1c_id)) {
                $this->markWaiting($receipt);

                return 'skipped';
            }
        }

        $endpoint = OneCSyncType::GoodsReceipts->endpoint();
        $key = "goods_receipt:{$receipt->id}";
        $payload = self::payload($receipt, $endpoint);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'goods_receipts.push',
            'entity_type' => $receipt->getMorphClass(),
            'entity_id' => $receipt->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'number' => $receipt->number],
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
            $this->markFailed($receipt);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        GoodsReceipt::query()->whereKey($receipt->id)->toBase()->update([
            'external_1c_id' => (string) $newId,
            'external_1c_number' => filled($number) && is_scalar($number) ? (string) $number : null,
            'sync_state' => SyncState::Synced->value,
            'synced_at' => now(),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);
        $log->update(['status' => IntegrationLogStatus::Success, 'response' => ['external_1c_id' => (string) $newId], 'records_created' => 1, 'finished_at' => now()]);
        app(GoodsReceiptExpenseSync::class)->receiptReady($receipt->id);

        return 'created';
    }

    /**
     * The receipt as sent to 1C (G30): number, received date, supplier, warehouse, PO, the supplier's waybill no.;
     * lines with accepted qty > 0 at the PO price with VAT, currency and rate, and the serials. Renamed through the
     * endpoint's fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(GoodsReceipt $receipt, array $endpoint): array
    {
        $purchaseOrder = $receipt->purchaseOrder;

        $header = [
            'id' => $receipt->id,
            'number' => $receipt->number,
            'date' => self::date($receipt->received_at),
            'company_external_id' => $receipt->company?->external_1c_id,
            'company_tax_id' => $receipt->company?->tax_id,
            'warehouse_external_id' => $receipt->warehouse?->external_1c_id,
            'warehouse_code' => $receipt->warehouse?->code,
            'purchase_order_external_id' => $purchaseOrder?->external_1c_id,
            'purchase_order_number' => $purchaseOrder?->number,
            'supplier_delivery_note' => $receipt->supplier_delivery_note,
            'currency' => $purchaseOrder?->currency ?? 'UZS',
            'exchange_rate' => $purchaseOrder?->exchange_rate === null ? null : (float) $purchaseOrder->exchange_rate,
        ];

        $lines = $receipt->items
            ->filter(fn (GoodsReceiptItem $item): bool => Quantity::milli($item->qty_received) > 0)
            ->map(fn (GoodsReceiptItem $item): array => OutboundPusher::mapOut([
                'line_no' => (int) $item->line_no,
                'product_external_id' => $item->product?->external_1c_id,
                'sku' => $item->purchaseOrderItem?->sku,
                'unit' => $item->purchaseOrderItem?->unit,
                'qty' => (float) $item->qty_received,
                'unit_price' => (float) $item->purchaseOrderItem?->unit_price,
                'vat_rate' => (float) $item->purchaseOrderItem?->vat_rate,
                'serials' => $item->serialList(),
            ], (array) ($endpoint['line_fields'] ?? [])))
            ->values()->all();

        $mapped = OutboundPusher::mapOut($header, (array) ($endpoint['fields'] ?? []));
        $mapped[$endpoint['lines_key'] ?? 'lines'] = $lines;

        return $mapped;
    }

    private static function date(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone((string) config('one_c.timezone'))->format((string) config('one_c.date_format'));
    }

    /**
     * The PO isn't in 1C yet: push it now (when its line is configured), so the receipt can follow.
     */
    private function pushPurchaseOrderFirst(GoodsReceipt $receipt, SyncTrigger $trigger): void
    {
        if ($receipt->purchaseOrder === null || ! PurchaseOrderSync::isConfigured()) {
            return;
        }

        try {
            app(PurchaseOrderSync::class)->push($receipt->purchaseOrder->id, $trigger);
        } catch (OneCException) {
            // Recorded on the PO; the receipt keeps waiting.
        }

        $receipt->purchaseOrder->refresh();
    }

    private function markWaiting(GoodsReceipt $receipt): void
    {
        GoodsReceipt::query()->whereKey($receipt->id)->toBase()->update([
            'sync_attempts' => DB::raw('sync_attempts + 1'),
            'sync_next_attempt_at' => now()->addMinutes(self::delay((int) $receipt->sync_attempts + 1)),
        ]);
    }

    private function markFailed(GoodsReceipt $receipt): void
    {
        $attempts = (int) GoodsReceipt::query()->whereKey($receipt->id)->value('sync_attempts') + 1;

        GoodsReceipt::query()->whereKey($receipt->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(self::delay($attempts)),
            'sync_state' => SyncState::Failed->value,
        ]);
    }

    public static function delay(int $attempts): int
    {
        return OfferSync::BACKOFF_MINUTES[min($attempts, count(OfferSync::BACKOFF_MINUTES)) - 1];
    }
}
