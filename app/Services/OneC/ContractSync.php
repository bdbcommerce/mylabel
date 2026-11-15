<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushSalesContractToOneC;
use App\Models\IntegrationLog;
use App\Models\SalesContract;
use App\Services\OneC\Handlers\OutboundPusher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales contracts → 1C (user, 2026-10-21), the same queue pattern as offers (OfferSync): a new contract is marked
 * "waiting for 1C" and one push is queued after commit. The push creates the contract in 1C and keeps the returned
 * 1C id; a contract never changes afterwards, so there is nothing to update. A failed push backs off 1 → 5 → 15 →
 * 60 min (then hourly, via the every-minute "Contracts → 1C" run) and, once unsynced for 24 h, is flagged as a sync
 * problem. Nothing in the CRM waits for this. While the endpoint is not configured contracts quietly stay waiting.
 */
class ContractSync
{
    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::SalesContracts->isConfigured();
    }

    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<SalesContract>
     */
    public static function dueQuery(): Builder
    {
        return SalesContract::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()));
    }

    /**
     * "Sync now": every unsynced contract is due right away.
     */
    public static function retryAllNow(): int
    {
        return SalesContract::query()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * A new contract: waiting for 1C, pushed once the creating transaction has committed.
     */
    public function markChanged(SalesContract $contract): void
    {
        $now = now();

        SalesContract::query()->whereKey($contract->id)->toBase()->update([
            'sync_version' => DB::raw('sync_version + 1'),
            'sync_state' => DB::raw("case when sync_state = '".SyncState::Failed->value."' then sync_state else '".SyncState::Pending->value."' end"),
            'sync_pending_since' => DB::raw("coalesce(sync_pending_since, '".$now->format('Y-m-d H:i:s')."')"),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => $now,
        ]);

        if ($contract->sync_state !== SyncState::Failed) {
            $contract->setAttribute('sync_state', SyncState::Pending)->syncOriginalAttribute('sync_state');
        }

        if (self::isConfigured()) {
            PushSalesContractToOneC::dispatch($contract->id)->afterCommit();
        }
    }

    /**
     * Create the contract in 1C. Returns 'created' | 'skipped'.
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(int $contractId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $contract = SalesContract::query()->with('company')->find($contractId);

        if ($contract === null || ! self::isConfigured() || $contract->sync_state === null || $contract->sync_state === SyncState::Synced || filled($contract->external_1c_id)) {
            return 'skipped';
        }

        $endpoint = OneCSyncType::SalesContracts->endpoint();
        $version = (int) $contract->sync_version;
        $key = "sales_contract:{$contract->id}:v{$version}";
        $payload = OutboundPusher::mapOut([
            'number' => $contract->number,
            'seq' => $contract->seq,
            'year' => $contract->year,
            'date' => $contract->contract_date?->format('Y-m-d'),
            'type' => $contract->type->value,
            'company_external_id' => $contract->company?->external_1c_id,
            'company_tax_id' => $contract->company?->tax_id,
        ], (array) ($endpoint['fields'] ?? []));

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'sales_contracts.push',
            'entity_type' => $contract->getMorphClass(),
            'entity_id' => (string) $contract->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => 'create', 'version' => $version],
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
            $this->markFailed($contract);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        SalesContract::query()->whereKey($contract->id)->toBase()->update([
            'external_1c_id' => (string) $newId,
            'external_1c_number' => filled($number) && is_scalar($number) ? (string) $number : null,
            'sync_state' => SyncState::Synced->value,
            'synced_version' => $version,
            'synced_at' => now(),
            'sync_pending_since' => null,
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);
        $log->update(['status' => IntegrationLogStatus::Success, 'response' => ['external_1c_id' => (string) $newId], 'records_created' => 1, 'finished_at' => now()]);

        return 'created';
    }

    private function markFailed(SalesContract $contract): void
    {
        $fresh = SalesContract::query()->whereKey($contract->id)->first(['id', 'sync_attempts', 'sync_pending_since', 'sync_state']);
        $attempts = (int) $fresh->sync_attempts + 1;
        $delay = OfferSync::BACKOFF_MINUTES[min($attempts, count(OfferSync::BACKOFF_MINUTES)) - 1];
        $isProblem = $fresh->sync_pending_since instanceof Carbon && $fresh->sync_pending_since->lte(now()->subHours(OfferSync::PROBLEM_AFTER_HOURS));

        SalesContract::query()->whereKey($contract->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes($delay),
            'sync_state' => $isProblem ? SyncState::Failed->value : ($fresh->sync_state?->value ?? SyncState::Pending->value),
        ]);
    }
}
