<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\ServiceItemKind;
use App\Enums\ServiceTicketStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushServicePartsToOneC;
use App\Models\IntegrationLog;
use App\Models\ServiceTicket;
use App\Models\ServiceTicketItem;
use App\Models\Warehouse;
use App\Services\OneC\Handlers\OutboundPusher;
use App\Services\Pricing\StockAvailability;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Service parts used" → 1C (S14 R6, `.claude/integrations/1c-api.md` §7g): one document per closed ticket that has
 * goods lines, sent once (idempotency key service_ticket:{id}:parts), with a billable flag per line (1C posts billable
 * lines as a realisation to the client, the rest as a write-off; the accountant confirms at live setup). Queued like
 * shipments: marked waiting on close, one push after commit, failures back off 1 → 5 → 15 → 60 min (then hourly via
 * the every-minute "Service parts → 1C" run), "1C problem" from the FIRST failure. A client with no 1C id yet waits
 * ("Waiting for the client in 1C", never flagged). Never sent: notes, diagnosis, fault, user ids, statuses, the ticket
 * itself (Q11). The ticket's invoice waits for this document when it bills parts.
 */
class ServicePartsSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::ServiceParts->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<ServiceTicket>
     */
    public static function dueQuery(): Builder
    {
        return ServiceTicket::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsent parts document is due right away.
     */
    public static function retryAllNow(): int
    {
        return ServiceTicket::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A just-closed ticket (inside its transaction): queued when it used goods, else nothing is sent.
     */
    public function markClosed(ServiceTicket $ticket): void
    {
        $parts = $ticket->hasPartsLines();

        $ticket->forceFill([
            'sync_state' => $parts ? SyncState::Pending : null,
            'sync_attempts' => 0,
            'sync_next_attempt_at' => $parts ? now() : null,
        ])->save();

        if ($parts && self::isConfigured()) {
            PushServicePartsToOneC::dispatch($ticket->id)->afterCommit();
        }
    }

    /**
     * Send the parts document. Returns 'created' | 'skipped' (nothing to do, or still waiting for the client in 1C).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $ticketId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $ticket = ServiceTicket::query()->with(['company', 'equipment.product', 'items.product', 'items.equipment'])->find($ticketId);

        if ($ticket === null || ! self::isConfigured() || $ticket->status !== ServiceTicketStatus::Closed
            || ! in_array($ticket->sync_state, [SyncState::Pending, SyncState::Failed], true) || filled($ticket->external_1c_id)) {
            return 'skipped';
        }

        if ($ticket->company_id !== null && blank($ticket->company?->external_1c_id)) {
            $this->markWaiting($ticket);

            return 'skipped';
        }

        $endpoint = OneCSyncType::ServiceParts->endpoint();
        $key = "service_ticket:{$ticket->id}:parts";
        $payload = self::payload($ticket, $endpoint);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'service_parts.push',
            'entity_type' => $ticket->getMorphClass(),
            'entity_id' => $ticket->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'number' => $ticket->number],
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
            $this->markFailed($ticket);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        ServiceTicket::query()->whereKey($ticket->id)->toBase()->update([
            'external_1c_id' => (string) $newId,
            'external_1c_number' => filled($number) && is_scalar($number) ? (string) $number : null,
            'sync_state' => SyncState::Synced->value,
            'synced_at' => now(),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);
        $log->update(['status' => IntegrationLogStatus::Success, 'response' => ['external_1c_id' => (string) $newId], 'records_created' => 1, 'finished_at' => now()]);
        app(InvoiceSync::class)->serviceTicketReady($ticket->id);

        return 'created';
    }

    /**
     * The document as sent to 1C (§7g): header with the ticket number, close date, warehouse, client (null for a
     * pre-sale test or an internal repair), billing and the repaired unit as text; goods lines with qty > 0, each with
     * its billable flag and the part's serial. Renamed through the endpoint's fields / line_fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(ServiceTicket $ticket, array $endpoint): array
    {
        $warehouseId = app(StockAvailability::class)->defaultWarehouseId();
        $warehouse = $warehouseId === null ? null : Warehouse::query()->find($warehouseId);
        $unit = $ticket->equipment;

        $header = [
            'id' => $ticket->id,
            'number' => $ticket->number,
            'date' => self::date($ticket->closed_at),
            'warehouse_external_id' => $warehouse?->external_1c_id,
            'warehouse_code' => $warehouse?->code,
            'company_external_id' => $ticket->company?->external_1c_id,
            'company_tax_id' => $ticket->company?->tax_id,
            'ticket_type' => $ticket->type->value,
            'billing' => $ticket->billing->value,
            'unit_product_external_id' => $unit?->product?->external_1c_id,
            'unit_sku' => $unit?->product?->sku,
            'unit_model' => $unit?->displayName(),
            'unit_serial' => $unit?->serial_number,
            'currency' => $ticket->currency ?? 'UZS',
        ];

        $lines = $ticket->items
            ->filter(fn (ServiceTicketItem $item): bool => $item->kind === ServiceItemKind::Part && (float) $item->qty > 0)
            ->map(fn (ServiceTicketItem $item): array => OutboundPusher::mapOut([
                'line_no' => (int) $item->line_no,
                'product_external_id' => $item->product?->external_1c_id,
                'sku' => $item->sku,
                'unit' => $item->unit,
                'qty' => (float) $item->qty,
                'unit_price' => (float) $item->unit_price,
                'discount_pct' => (float) $item->discount_pct,
                'vat_rate' => (float) $item->vat_rate,
                'line_total' => (float) $item->line_total,
                'vat_amount' => (float) $item->vat_amount,
                'billable' => (bool) $item->is_billable,
                'serial' => $item->equipment?->serial_number,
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
     * Back off like a failed push but stay pending: waiting for the client in 1C is not a sync problem.
     */
    private function markWaiting(ServiceTicket $ticket): void
    {
        $attempts = (int) $ticket->sync_attempts + 1;

        ServiceTicket::query()->whereKey($ticket->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(self::delay($attempts)),
        ]);
    }

    private function markFailed(ServiceTicket $ticket): void
    {
        $attempts = (int) ServiceTicket::query()->whereKey($ticket->id)->value('sync_attempts') + 1;

        ServiceTicket::query()->whereKey($ticket->id)->toBase()->update([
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
