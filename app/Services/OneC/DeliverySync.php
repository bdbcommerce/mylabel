<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushDeliveryToOneC;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\IntegrationLog;
use App\Services\OneC\Handlers\OutboundPusher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shipments → 1C (S10 F9–F12, `.claude/integrations/1c-api.md` §7d): a completed delivery with accepted goods is
 * sent once as a realisation; it never changes afterwards (idempotency key delivery:{id}). Queued like contracts:
 * marked waiting on completion, one push after commit, failures back off 1 → 5 → 15 → 60 min (then hourly via the
 * every-minute "Shipments → 1C" run) and are flagged "1C problem" from the FIRST failure (as orders). A delivery
 * whose order has no 1C id yet waits ("Waiting for the order in 1C", never flagged); the run pushes the order first.
 * Never sent: internal notes, photos, refused qty and its reason. Not configured: deliveries quietly stay waiting.
 */
class DeliverySync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::Deliveries->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<Delivery>
     */
    public static function dueQuery(): Builder
    {
        return Delivery::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsynced shipment is due right away.
     */
    public static function retryAllNow(): int
    {
        return Delivery::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A just-completed delivery (inside its transaction): queued when anything was accepted, else never sent (G4).
     */
    public function markCompleted(Delivery $delivery): void
    {
        $accepted = $delivery->items()->where('qty_accepted', '>', 0)->exists();

        $delivery->forceFill([
            'sync_state' => $accepted ? SyncState::Pending : null,
            'sync_attempts' => 0,
            'sync_next_attempt_at' => $accepted ? now() : null,
        ])->save();

        if ($accepted && self::isConfigured()) {
            PushDeliveryToOneC::dispatch($delivery->id)->afterCommit();
        }
    }

    /**
     * The order now has its 1C id: its waiting shipments are due right away.
     */
    public function orderReady(string $orderId): void
    {
        $ids = Delivery::query()->where('order_id', $orderId)->where('sync_state', SyncState::Pending->value)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        Delivery::whereKey($ids)->toBase()->update(['sync_attempts' => 0, 'sync_next_attempt_at' => now()]);

        if (self::isConfigured()) {
            $ids->each(fn (string $id) => PushDeliveryToOneC::dispatch($id)->afterCommit());
        }
    }

    /**
     * Send the shipment. Returns 'created' | 'skipped' (nothing to do, or still waiting for its order in 1C).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $deliveryId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $delivery = Delivery::query()->with(['order.salesContract', 'company', 'warehouse', 'items.orderItem.product'])->find($deliveryId);

        if ($delivery === null || ! self::isConfigured() || $delivery->sync_state === null || $delivery->sync_state === SyncState::Synced || filled($delivery->external_1c_id)) {
            return 'skipped';
        }

        if (blank($delivery->order?->external_1c_id)) {
            $this->pushOrderFirst($delivery, $trigger);

            if (blank($delivery->order?->external_1c_id)) {
                $this->markWaitingForOrder($delivery);

                return 'skipped';
            }
        }

        $endpoint = OneCSyncType::Deliveries->endpoint();
        $key = "delivery:{$delivery->id}";
        $payload = self::payload($delivery, $endpoint);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'deliveries.push',
            'entity_type' => $delivery->getMorphClass(),
            'entity_id' => $delivery->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'number' => $delivery->number],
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
            $this->markFailed($delivery);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        Delivery::query()->whereKey($delivery->id)->toBase()->update([
            'external_1c_id' => (string) $newId,
            'external_1c_number' => filled($number) && is_scalar($number) ? (string) $number : null,
            'sync_state' => SyncState::Synced->value,
            'synced_at' => now(),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);
        $log->update(['status' => IntegrationLogStatus::Success, 'response' => ['external_1c_id' => (string) $newId], 'records_created' => 1, 'finished_at' => now()]);
        // S11: the invoice billing this delivery can follow now.
        app(InvoiceSync::class)->deliveryReady($delivery->id);

        return 'created';
    }

    /**
     * The shipment as sent to 1C (F9): header with the order, client, contract, warehouse, date the client signed,
     * method, tracking and recipient; lines with the accepted qty and its amount (F12), lines with 0 accepted left
     * out. Renamed through the endpoint's fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(Delivery $delivery, array $endpoint): array
    {
        $order = $delivery->order;
        $contract = $order?->salesContract;

        $header = [
            'id' => $delivery->id,
            'number' => $delivery->number,
            'date' => self::date($delivery->delivered_at),
            'order_id' => $order?->id,
            'order_number' => $order?->number,
            'order_external_id' => $order?->external_1c_id,
            'company_external_id' => $delivery->company?->external_1c_id,
            'company_tax_id' => $delivery->company?->tax_id,
            'sales_contract_number' => $contract?->number,
            'sales_contract_date' => $contract?->contract_date?->format('Y-m-d'),
            'sales_contract_external_id' => $contract?->external_1c_id,
            'warehouse_external_id' => $delivery->warehouse?->external_1c_id,
            'warehouse_code' => $delivery->warehouse?->code,
            'method' => $delivery->method->value,
            'tracking_no' => $delivery->tracking_no,
            'recipient_name' => $delivery->recipient_name,
            'currency' => $order?->currency ?? 'UZS',
        ];

        $lines = $delivery->items
            ->filter(fn (DeliveryItem $item): bool => (float) $item->qty_accepted > 0)
            ->map(fn (DeliveryItem $item): array => OutboundPusher::mapOut([
                'line_no' => (int) ($item->orderItem?->line_no ?? $item->line_no),
                'product_external_id' => $item->orderItem?->product?->external_1c_id,
                'sku' => $item->orderItem?->sku,
                'unit' => $item->orderItem?->unit,
                'qty' => (float) $item->qty_accepted,
                'unit_price' => (float) $item->orderItem?->unit_price,
                'discount_pct' => (float) $item->orderItem?->discount_pct,
                'vat_rate' => (float) $item->orderItem?->vat_rate,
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
     * The order isn't in 1C yet: push it now (when the Orders line is configured), so the shipment can follow.
     */
    private function pushOrderFirst(Delivery $delivery, SyncTrigger $trigger): void
    {
        if ($delivery->order === null || ! OneCSyncType::Orders->isConfigured()) {
            return;
        }

        app(SyncRunner::class)->run(OneCSyncType::Orders, $trigger, null, $delivery->order->id);
        $delivery->order->refresh();
    }

    /**
     * Back off like a failed push but stay pending: waiting for the order is not a sync problem.
     */
    private function markWaitingForOrder(Delivery $delivery): void
    {
        $attempts = (int) $delivery->sync_attempts + 1;

        Delivery::query()->whereKey($delivery->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(self::delay($attempts)),
        ]);
    }

    private function markFailed(Delivery $delivery): void
    {
        $attempts = (int) Delivery::query()->whereKey($delivery->id)->value('sync_attempts') + 1;

        Delivery::query()->whereKey($delivery->id)->toBase()->update([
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
