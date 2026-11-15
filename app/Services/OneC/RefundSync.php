<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\RefundStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushRefundToOneC;
use App\Models\IntegrationLog;
use App\Models\Refund;
use App\Services\OneC\Handlers\OutboundPusher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Refund requests → 1C (S11 review §2.3/§6, `.claude/integrations/1c-api.md` §7f): a requested refund is sent once
 * (idempotency key refund:{id}); 1C replies with its request id / number, which its outgoing payment then references
 * (basis document) so the import can close the refund. Queued like invoices: one push after commit, failures back off
 * 1 → 5 → 15 → 60 min (then hourly via the every-minute "Refunds → 1C" run) and show "1C problem" from the FIRST
 * failure. Cancellations are never sent (staff cancel in 1C by hand). Not configured: refunds quietly stay waiting.
 */
class RefundSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::Refunds->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<Refund>
     */
    public static function dueQuery(): Builder
    {
        return Refund::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where('status', RefundStatus::Requested->value)
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    public static function retryAllNow(): int
    {
        return Refund::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A just-created refund (inside its transaction): queued, pushed after commit.
     */
    public function markRequested(Refund $refund): void
    {
        $refund->forceFill(['sync_state' => SyncState::Pending, 'sync_attempts' => 0, 'sync_next_attempt_at' => now()])->save();

        if (self::isConfigured()) {
            PushRefundToOneC::dispatch($refund->id)->afterCommit();
        }
    }

    /**
     * Returns 'created' | 'skipped'.
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $refundId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $refund = Refund::query()->with(['company'])->find($refundId);

        if ($refund === null || ! self::isConfigured() || ! in_array($refund->sync_state, [SyncState::Pending, SyncState::Failed], true)
            || filled($refund->external_1c_id) || $refund->status !== RefundStatus::Requested) {
            return 'skipped';
        }

        $endpoint = OneCSyncType::Refunds->endpoint();
        $key = "refund:{$refund->id}";

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'refunds.push',
            'entity_type' => $refund->getMorphClass(),
            'entity_id' => $refund->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'number' => $refund->number],
            'error' => null,
            'http_status' => null,
        ])->save();

        try {
            $header = config('one_c.idempotency_header');
            $response = $this->client->send((string) $endpoint['method'], (string) $endpoint['path'], (array) ($endpoint['query'] ?? []), self::payload($refund, $endpoint), filled($header) ? [(string) $header => $key] : []);
            $newId = data_get($response, $endpoint['response_id_path'] ?? 'id');

            if (blank($newId) || ! is_scalar($newId)) {
                throw new OneCException(__('crm.sync.errors.no_id_returned'), 422);
            }

            $number = data_get($response, $endpoint['response_number_path'] ?? 'number');
        } catch (OneCException $exception) {
            $attempts = (int) Refund::query()->whereKey($refund->id)->value('sync_attempts') + 1;
            Refund::query()->whereKey($refund->id)->toBase()->update([
                'sync_attempts' => $attempts,
                'sync_next_attempt_at' => now()->addMinutes(OfferSync::BACKOFF_MINUTES[min($attempts, count(OfferSync::BACKOFF_MINUTES)) - 1]),
                'sync_state' => SyncState::Failed->value,
            ]);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        Refund::query()->whereKey($refund->id)->toBase()->update([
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
     * The refund request as sent to 1C (review §6): id, number, date, the client, amount, reason and the client bank
     * account snapshot. Renamed through the endpoint's fields.
     *
     * @param  array<string, mixed>  $endpoint
     * @return array<string, mixed>
     */
    public static function payload(Refund $refund, array $endpoint): array
    {
        $account = (array) $refund->bank_account_snapshot;

        return OutboundPusher::mapOut([
            'id' => $refund->id,
            'number' => $refund->number,
            'date' => self::date($refund->created_at),
            'company_external_id' => $refund->company?->external_1c_id,
            'company_tax_id' => $refund->company?->tax_id,
            'amount' => (float) $refund->amount,
            'currency' => $refund->currency ?? 'UZS',
            'reason_code' => $refund->reason_code?->value,
            'reason_text' => $refund->reason_text ?? $refund->reason_code?->label(),
            'bank_name' => $account['bank_name'] ?? null,
            'bank_mfo' => $account['mfo'] ?? null,
            'bank_swift' => $account['swift'] ?? null,
            'bank_account' => $account['account_number'] ?? null,
            'bank_account_holder' => $account['holder'] ?? null,
        ], (array) ($endpoint['fields'] ?? []));
    }

    private static function date(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone((string) config('one_c.timezone'))->format((string) config('one_c.date_format'));
    }
}
