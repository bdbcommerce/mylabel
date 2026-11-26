<?php

namespace App\Services\OneC;

use App\Enums\ClientInvoiceStatus;
use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushClientInvoiceToOneC;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceItem;
use App\Models\IntegrationLog;
use App\Services\OneC\Handlers\OutboundPusher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Client invoices → 1C (S11 review §3/§6, `.claude/integrations/1c-api.md` §7e): an issued invoice is sent once and
 * never updated (idempotency key client_invoice:{id}); 1C replies with its id and number (stored, used for payment
 * matching). Queued like shipments: marked waiting on issue, one push after commit, failures back off
 * 1 → 5 → 15 → 60 min (then hourly via the every-minute "Client invoices → 1C" run) and are flagged "1C problem" from
 * the FIRST failure. A delivery invoice waits for its delivery in 1C ("Waiting for the delivery in 1C", E12, never
 * flagged), a service invoice for its order and a service-ticket invoice billing parts for the ticket's parts document
 * (S14); the run pushes the missing delivery / order / parts document first. Cancellations
 * are never sent. Not configured: invoices quietly stay waiting.
 */
class InvoiceSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::ClientInvoices->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<ClientInvoice>
     */
    public static function dueQuery(): Builder
    {
        return ClientInvoice::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where('status', '!=', ClientInvoiceStatus::Cancelled->value)
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsynced invoice is due right away.
     */
    public static function retryAllNow(): int
    {
        return ClientInvoice::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A just-issued invoice (inside its transaction): queued, pushed after commit.
     */
    public function markIssued(ClientInvoice $invoice): void
    {
        $invoice->forceFill(['sync_state' => SyncState::Pending, 'sync_attempts' => 0, 'sync_next_attempt_at' => now()])->save();

        if (self::isConfigured()) {
            PushClientInvoiceToOneC::dispatch($invoice->id)->afterCommit();
        }
    }

    /**
     * The delivery now has its 1C realisation id: its waiting invoice is due right away.
     */
    public function deliveryReady(string $deliveryId): void
    {
        $this->release(ClientInvoice::query()->where('delivery_id', $deliveryId));
    }

    /**
     * The order now has its 1C id: its waiting service invoices (no delivery) are due right away.
     */
    public function orderReady(string $orderId): void
    {
        $this->release(ClientInvoice::query()->where('order_id', $orderId)->whereNull('delivery_id'));
    }

    /**
     * S14: the ticket's "service parts used" document is in 1C now: its waiting invoice is due right away.
     */
    public function serviceTicketReady(string $ticketId): void
    {
        $this->release(ClientInvoice::query()->where('service_ticket_id', $ticketId));
    }

    /**
     * Send the invoice. Returns 'created' | 'skipped' (nothing to do, or still waiting for its delivery / order in 1C).
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $invoiceId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $invoice = $this->load($invoiceId);

        if (! $this->pushable($invoice)) {
            return 'skipped';
        }

        if (! $this->prerequisitesReady($invoice, $trigger)) {
            return 'skipped';
        }

        // Pushing the delivery / order first may already have sent this invoice (their "ready" hooks queue it).
        $invoice = $this->load($invoiceId);

        if (! $this->pushable($invoice)) {
            return 'skipped';
        }

        $endpoint = OneCSyncType::ClientInvoices->endpoint();
        $key = "client_invoice:{$invoice->id}";
        $payload = self::payload($invoice, $endpoint);

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'client_invoices.push',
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

        ClientInvoice::query()->whereKey($invoice->id)->toBase()->update([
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
     * The invoice as sent to 1C (review §6): header with the client, contract, order, the delivery it bills (with its
     * realisation id; null for service invoices), dates, totals and our bank account; lines with the order line no,
     * product, qty and amounts. Renamed through the endpoint's fields / line_fields. Never: the internal note.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(ClientInvoice $invoice, array $endpoint): array
    {
        $order = $invoice->order;
        $delivery = $invoice->delivery;
        $contract = $invoice->salesContract ?? $order?->salesContract;

        $header = [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => self::date($invoice->issued_at),
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'company_external_id' => $invoice->company?->external_1c_id,
            'company_tax_id' => $invoice->company?->tax_id,
            'sales_contract_number' => $contract?->number,
            'sales_contract_date' => $contract?->contract_date?->format('Y-m-d'),
            'sales_contract_external_id' => $contract?->external_1c_id,
            'order_id' => $order?->id,
            'order_number' => $order?->number,
            'order_external_id' => $order?->external_1c_id,
            'delivery_id' => $delivery?->id,
            'delivery_number' => $delivery?->number,
            'delivery_external_id' => $delivery?->external_1c_id,
            // S14: a service-ticket invoice (no order, no delivery): the ticket and its parts document in 1C.
            'service_ticket_id' => $invoice->serviceTicket?->id,
            'service_ticket_number' => $invoice->serviceTicket?->number,
            'service_parts_external_id' => $invoice->serviceTicket?->external_1c_id,
            'currency' => $invoice->currency ?? 'UZS',
            'subtotal' => (float) $invoice->subtotal,
            'vat_total' => (float) $invoice->vat_total,
            'total' => (float) $invoice->total,
            'bank_account' => $invoice->bank_details['bank_account'] ?? null,
        ];

        $lines = $invoice->items->map(fn (ClientInvoiceItem $item): array => OutboundPusher::mapOut([
            'line_no' => (int) $item->line_no,
            'order_line_no' => $item->orderItem?->line_no === null ? null : (int) $item->orderItem->line_no,
            'product_external_id' => $item->product?->external_1c_id,
            'sku' => $item->sku,
            'unit' => $item->unit,
            'qty' => (float) $item->qty,
            'unit_price' => (float) $item->unit_price,
            'discount_pct' => (float) $item->discount_pct,
            'vat_rate' => (float) $item->vat_rate,
            'line_total' => (float) $item->line_total,
            'vat_amount' => (float) $item->vat_amount,
        ], (array) ($endpoint['line_fields'] ?? [])))->values()->all();

        $mapped = OutboundPusher::mapOut($header, (array) ($endpoint['fields'] ?? []));
        $mapped[$endpoint['lines_key'] ?? 'lines'] = $lines;

        return $mapped;
    }

    private function load(string $invoiceId): ?ClientInvoice
    {
        return ClientInvoice::query()->with(['order.salesContract', 'delivery', 'serviceTicket', 'company', 'salesContract', 'items.orderItem', 'items.product'])->find($invoiceId);
    }

    private function pushable(?ClientInvoice $invoice): bool
    {
        return $invoice !== null
            && self::isConfigured()
            && in_array($invoice->sync_state, [SyncState::Pending, SyncState::Failed], true)
            && blank($invoice->external_1c_id)
            && ! in_array($invoice->status, [ClientInvoiceStatus::Draft, ClientInvoiceStatus::Cancelled], true);
    }

    /**
     * A delivery invoice needs the delivery's realisation in 1C, a service invoice its order: push the missing one
     * first; if it is still missing, back off and stay waiting (never flagged).
     */
    private function prerequisitesReady(ClientInvoice $invoice, SyncTrigger $trigger): bool
    {
        if ($invoice->delivery !== null) {
            if (filled($invoice->delivery->external_1c_id)) {
                return true;
            }

            try {
                app(DeliverySync::class)->push($invoice->delivery->id, $trigger);
            } catch (OneCException) {
                // Recorded on the delivery ("1C problem" there); the invoice keeps waiting.
            }

            if (filled($invoice->delivery->fresh()?->external_1c_id)) {
                return true;
            }
        } elseif ($invoice->order !== null) {
            if (filled($invoice->order->external_1c_id)) {
                return true;
            }

            if (OneCSyncType::Orders->isConfigured()) {
                app(SyncRunner::class)->run(OneCSyncType::Orders, $trigger, null, $invoice->order->id);
            }

            if (filled($invoice->order->fresh()?->external_1c_id)) {
                return true;
            }
        } elseif ($invoice->serviceTicket !== null && $invoice->serviceTicket->hasPartsLines()) {
            // S14 R6: an invoice billing parts waits for the ticket's parts document in 1C ("Waiting for the parts in
            // 1C", never flagged); the run pushes the document first.
            if (filled($invoice->serviceTicket->external_1c_id)) {
                return true;
            }

            try {
                app(ServicePartsSync::class)->push($invoice->serviceTicket->id, $trigger);
            } catch (OneCException) {
                // Recorded on the ticket ("1C problem" there); the invoice keeps waiting.
            }

            if (filled($invoice->serviceTicket->fresh()?->external_1c_id)) {
                return true;
            }
        } else {
            return true;
        }

        $this->markWaiting($invoice);

        return false;
    }

    /**
     * @param  Builder<ClientInvoice>  $query
     */
    private function release(Builder $query): void
    {
        $ids = $query->where('sync_state', SyncState::Pending->value)->where('status', '!=', ClientInvoiceStatus::Cancelled->value)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        ClientInvoice::whereKey($ids)->toBase()->update(['sync_attempts' => 0, 'sync_next_attempt_at' => now()]);

        if (self::isConfigured()) {
            $ids->each(fn (string $id) => PushClientInvoiceToOneC::dispatch($id)->afterCommit());
        }
    }

    private static function date(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone((string) config('one_c.timezone'))->format((string) config('one_c.date_format'));
    }

    /**
     * Back off like a failed push but stay pending: waiting for the delivery / order is not a sync problem.
     */
    private function markWaiting(ClientInvoice $invoice): void
    {
        $attempts = (int) $invoice->sync_attempts + 1;

        ClientInvoice::query()->whereKey($invoice->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(self::delay($attempts)),
        ]);
    }

    private function markFailed(ClientInvoice $invoice): void
    {
        $attempts = (int) ClientInvoice::query()->whereKey($invoice->id)->value('sync_attempts') + 1;

        ClientInvoice::query()->whereKey($invoice->id)->toBase()->update([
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
