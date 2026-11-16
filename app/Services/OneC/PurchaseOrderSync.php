<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushPurchaseOrderToOneC;
use App\Models\IntegrationLog;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\OneC\Handlers\OutboundPusher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Purchase orders → 1C (S12 review G27–G29, C3; `.claude/integrations/1c-api.md` §8). Every approval (auto or by an
 * admin) is a new version: the first push creates the PO in 1C with its lines, a push after a re-approval sends the
 * whole document again through the 'update' endpoint. Idempotency key purchase_order:{id}:v{n}. Status changes
 * (sent, received, closed, cancelled) are never sent (G28: staff close / cancel it in 1C by hand, the page reminds
 * them). Never sent: the internal note, order_item_id, user ids.
 *
 * A PO whose supplier has no 1C id waits ("Waiting for the supplier in 1C", never flagged): the push first runs the
 * create-by-STIR for the supplier; a foreign supplier (no STIR) waits until someone links it to its 1C card
 * (supplierNeedsManualOneCLink()). A failed push is flagged "1C problem" from the FIRST failure and backs off
 * 1 → 5 → 15 → 60 min (then hourly) through the every-minute "Purchase orders → 1C" run. Not configured: POs quietly
 * stay waiting.
 */
class PurchaseOrderSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::PurchaseOrders->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<PurchaseOrder>
     */
    public static function dueQuery(): Builder
    {
        return PurchaseOrder::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->whereIn('status', array_map(fn ($status): string => $status->value, PurchaseOrder::ONE_C_STATUSES))
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsynced PO is due right away.
     */
    public static function retryAllNow(): int
    {
        return PurchaseOrder::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A just-approved PO (inside its transaction): a new version waiting for 1C, pushed after commit.
     */
    public function markApproved(PurchaseOrder $purchaseOrder): void
    {
        $purchaseOrder->forceFill([
            'sync_version' => (int) $purchaseOrder->sync_version + 1,
            'sync_state' => SyncState::Pending,
            'sync_attempts' => 0,
            'sync_next_attempt_at' => now(),
        ])->save();

        if (self::isConfigured()) {
            PushPurchaseOrderToOneC::dispatch($purchaseOrder->id)->afterCommit();
        }
    }

    /**
     * Back to draft or cancelled: the waiting version will never be sent (1C keeps what it had, if anything).
     */
    public function forget(PurchaseOrder $purchaseOrder): void
    {
        $purchaseOrder->forceFill(['sync_state' => null, 'sync_attempts' => 0, 'sync_next_attempt_at' => null]);
    }

    /**
     * The supplier now has its 1C id: its waiting POs are due right away.
     */
    public function companyReady(int $companyId): void
    {
        $ids = PurchaseOrder::query()->where('company_id', $companyId)
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        PurchaseOrder::whereKey($ids)->toBase()->update(['sync_attempts' => 0, 'sync_next_attempt_at' => now()]);

        if (self::isConfigured()) {
            $ids->each(fn (string $id) => PushPurchaseOrderToOneC::dispatch($id)->afterCommit());
        }
    }

    /**
     * Send the PO's current version. Returns 'created' | 'updated' | 'skipped' (nothing to do, or still waiting).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $purchaseOrderId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $purchaseOrder = PurchaseOrder::query()->with(['company' => fn ($query) => $query->withTrashed(), 'warehouse', 'items.product'])->find($purchaseOrderId);

        if ($purchaseOrder === null || ! self::isConfigured() || ! in_array($purchaseOrder->status, PurchaseOrder::ONE_C_STATUSES, true)) {
            return 'skipped';
        }

        $version = (int) $purchaseOrder->sync_version;

        if ($purchaseOrder->sync_state === null || ($purchaseOrder->sync_state === SyncState::Synced && $purchaseOrder->synced_version === $version)) {
            return 'skipped';
        }

        if (blank($purchaseOrder->company?->external_1c_id)) {
            $this->createSupplierFirst($purchaseOrder, $trigger);

            if (blank($purchaseOrder->company?->external_1c_id)) {
                $this->markWaiting($purchaseOrder);

                return 'skipped';
            }
        }

        $endpoint = OneCSyncType::PurchaseOrders->endpoint();
        $externalId = $purchaseOrder->external_1c_id;
        $operation = blank($externalId) ? 'create' : 'update';
        $target = $operation === 'create' ? $endpoint : (array) ($endpoint['update'] ?? []);

        if (blank($target['method'] ?? null) || blank($target['path'] ?? null)) {
            // 1C has the PO but no update endpoint is configured yet: keep waiting (backed off), never flagged.
            $this->markWaiting($purchaseOrder);

            return 'skipped';
        }

        $key = "purchase_order:{$purchaseOrder->id}:v{$version}";
        $payload = self::payload($purchaseOrder, $endpoint) + ($operation === 'update' ? ['external_1c_id' => $externalId] : []);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'purchase_orders.push',
            'entity_type' => $purchaseOrder->getMorphClass(),
            'entity_id' => $purchaseOrder->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => $operation, 'number' => $purchaseOrder->number, 'version' => $version],
            'error' => null,
            'http_status' => null,
        ])->save();

        try {
            $header = config('one_c.idempotency_header');
            $response = $this->client->send(
                (string) $target['method'],
                str_replace('{external_1c_id}', rawurlencode((string) $externalId), (string) $target['path']),
                (array) ($endpoint['query'] ?? []),
                $payload,
                filled($header) ? [(string) $header => $key] : [],
            );

            $ids = [];

            if ($operation === 'create') {
                $newId = data_get($response, $endpoint['response_id_path'] ?? 'id');

                if (blank($newId) || ! is_scalar($newId)) {
                    throw new OneCException(__('crm.sync.errors.no_id_returned'), 422);
                }

                $ids['external_1c_id'] = (string) $newId;
            }

            $number = data_get($response, $endpoint['response_number_path'] ?? 'number');

            if (filled($number) && is_scalar($number)) {
                $ids['external_1c_number'] = (string) $number;
            }
        } catch (OneCException $exception) {
            $this->markFailed($purchaseOrder);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        $this->markSynced($purchaseOrder, $version, $ids);

        if ($operation === 'create') {
            // Receipts waiting for this PO in 1C (G30) go now.
            app(GoodsReceiptSync::class)->purchaseOrderReady($purchaseOrder->id);
        }
        $log->update([
            'status' => IntegrationLogStatus::Success,
            'response' => $ids ?: null,
            'records_created' => $operation === 'create' ? 1 : 0,
            'records_updated' => $operation === 'create' ? 0 : 1,
            'finished_at' => now(),
        ]);

        return $operation === 'create' ? 'created' : 'updated';
    }

    /**
     * The PO as sent to 1C ("Заказ поставщику", review §F table): header with the supplier, warehouse, currency, dates
     * and totals; every line with the product's 1C id, qty, price incl. VAT and VAT. Never the note, order_item_id
     * or user ids. Renamed through the endpoint's fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(PurchaseOrder $purchaseOrder, array $endpoint): array
    {
        $supplier = $purchaseOrder->company;

        $header = [
            'id' => $purchaseOrder->id,
            'number' => $purchaseOrder->number,
            'date' => self::date($purchaseOrder->created_at),
            'approved_at' => self::date($purchaseOrder->approved_at),
            'company_external_id' => $supplier?->external_1c_id,
            'company_tax_id' => $supplier?->tax_id,
            'warehouse_external_id' => $purchaseOrder->warehouse?->external_1c_id,
            'warehouse_code' => $purchaseOrder->warehouse?->code,
            'currency' => $purchaseOrder->currency,
            'exchange_rate' => $purchaseOrder->exchange_rate === null ? null : (float) $purchaseOrder->exchange_rate,
            'exchange_rate_date' => $purchaseOrder->exchange_rate_date?->format('Y-m-d'),
            'expected_at' => $purchaseOrder->expected_at?->format('Y-m-d'),
            'supplier_ref' => $purchaseOrder->supplier_ref,
            'subtotal' => (float) $purchaseOrder->subtotal,
            'vat_total' => (float) $purchaseOrder->vat_total,
            'total' => (float) $purchaseOrder->total,
            'version' => (int) $purchaseOrder->sync_version,
        ];

        $lines = $purchaseOrder->items
            ->map(fn (PurchaseOrderItem $item): array => OutboundPusher::mapOut([
                'line_no' => (int) $item->line_no,
                'product_external_id' => $item->product?->external_1c_id,
                'sku' => $item->sku,
                'name' => $item->name,
                'unit' => $item->unit,
                'qty' => (float) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'vat_rate' => (float) $item->vat_rate,
                'line_total' => (float) $item->line_total,
                'vat_amount' => (float) $item->vat_amount,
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
     * The supplier isn't in 1C yet: create it from its STIR now (when that line is configured), so the PO can follow.
     * A foreign supplier (no STIR) can't be created this way; it waits for a manual link (G29).
     */
    private function createSupplierFirst(PurchaseOrder $purchaseOrder, SyncTrigger $trigger): void
    {
        $supplier = $purchaseOrder->company;

        if ($supplier === null || blank($supplier->tax_id) || $supplier->is_foreign || ! OneCSyncType::CompanyCreate->isConfigured()) {
            return;
        }

        app(SyncRunner::class)->run(OneCSyncType::CompanyCreate, $trigger, null, (string) $supplier->id);
        $supplier->refresh();
    }

    /**
     * Version $version is in 1C. Synced only if no newer approval happened meanwhile (else that version's push
     * follows). The 1C id is only ever added, never cleared.
     *
     * @param  array<string, string>  $ids
     */
    private function markSynced(PurchaseOrder $purchaseOrder, int $version, array $ids): void
    {
        $synced = PurchaseOrder::query()->whereKey($purchaseOrder->id)->where('sync_version', $version)->toBase()->update($ids + [
            'sync_state' => SyncState::Synced->value,
            'synced_version' => $version,
            'synced_at' => now(),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);

        if ($synced === 0) {
            PurchaseOrder::query()->whereKey($purchaseOrder->id)->toBase()->update($ids + ['synced_version' => $version, 'synced_at' => now()]);
        }
    }

    /**
     * Back off like a failed push but stay pending: waiting for the supplier is not a sync problem.
     */
    private function markWaiting(PurchaseOrder $purchaseOrder): void
    {
        PurchaseOrder::query()->whereKey($purchaseOrder->id)->toBase()->update([
            'sync_attempts' => DB::raw('sync_attempts + 1'),
            'sync_next_attempt_at' => now()->addMinutes(self::delay((int) $purchaseOrder->sync_attempts + 1)),
        ]);
    }

    private function markFailed(PurchaseOrder $purchaseOrder): void
    {
        $attempts = (int) PurchaseOrder::query()->whereKey($purchaseOrder->id)->value('sync_attempts') + 1;

        PurchaseOrder::query()->whereKey($purchaseOrder->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(self::delay($attempts)),
            'sync_state' => SyncState::Failed->value,
        ]);
    }

    private static function delay(int $attempts): int
    {
        return OfferSync::BACKOFF_MINUTES[min($attempts, count(OfferSync::BACKOFF_MINUTES)) - 1];
    }
}
