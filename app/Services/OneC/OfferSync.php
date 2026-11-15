<?php

namespace App\Services\OneC;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OfferSource;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Jobs\PushOfferToOneC;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Services\OneC\Handlers\DocumentPusher;
use App\Services\OneC\Handlers\OutboundPusher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Offers → 1C (user, 2026-10-20). Every change bumps offers.sync_version, marks the offer "waiting for 1C" and
 * queues one push per offer (coalesced: the push always sends the version current when it runs). The first
 * successful push creates the offer in 1C and keeps the returned id for every later update/delete. A failed push
 * backs off 1 → 5 → 15 → 60 min (then hourly) and, once the offer has been unsynced for 24 h, is flagged as a
 * sync problem. Nothing in the CRM waits for this. While the endpoint is not configured offers just stay pending.
 */
class OfferSync
{
    /**
     * Minutes to wait after the 1st, 2nd, 3rd, 4th+ failed attempt.
     *
     * @var list<int>
     */
    public const BACKOFF_MINUTES = [1, 5, 15, 60];

    public const PROBLEM_AFTER_HOURS = 24;

    public function __construct(private OneCClient $client) {}

    public static function isConfigured(): bool
    {
        return OneCSyncType::Offers->isConfigured();
    }

    /**
     * Offers waiting for a (re)try now: pending or flagged, and their back-off has passed.
     */
    public static function hasDue(): bool
    {
        return self::dueQuery()->exists();
    }

    /**
     * @return Builder<Offer>
     */
    public static function dueQuery(): Builder
    {
        return Offer::withTrashed()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->where(fn ($query) => $query->whereNull('sync_next_attempt_at')->orWhere('sync_next_attempt_at', '<=', now()))
            // A website draft of a company still under verification waits (S4): never sent, never flagged.
            ->where(fn ($query) => $query->whereNotNull('offers.deleted_at')
                ->orWhereHas('company', fn ($company) => $company->withTrashed()->where('registration_status', RegistrationStatus::Approved)));
    }

    /**
     * "Sync now": every unsynced offer is due right away.
     */
    public static function retryAllNow(): int
    {
        return Offer::withTrashed()
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->toBase()
            ->update(['sync_next_attempt_at' => now()]);
    }

    /**
     * Record a change: a new version waiting for 1C. Written with a plain query (no events, updated_at untouched).
     * A flagged offer stays flagged, and the "unsynced since" time keeps its first value.
     */
    public function markChanged(Offer|string $offer, bool $dispatch = true): void
    {
        $id = $offer instanceof Offer ? (string) $offer->getKey() : $offer;
        $now = now();

        Offer::withTrashed()->whereKey($id)->toBase()->update([
            'sync_version' => DB::raw('sync_version + 1'),
            'sync_state' => DB::raw("case when sync_state = '".SyncState::Failed->value."' then sync_state else '".SyncState::Pending->value."' end"),
            'sync_pending_since' => DB::raw("coalesce(sync_pending_since, '".$now->format('Y-m-d H:i:s')."')"),
            'sync_attempts' => 0,
            'sync_next_attempt_at' => $now,
        ]);

        if ($offer instanceof Offer && $offer->sync_state !== SyncState::Failed) {
            $offer->setAttribute('sync_state', SyncState::Pending)->syncOriginalAttribute('sync_state');
        }

        if ($dispatch && self::isConfigured()) {
            PushOfferToOneC::dispatch($id)->afterCommit()->delay(now()->addSeconds((int) config('one_c.offers_debounce_seconds', 5)));
        }
    }

    /**
     * Push the offer's current version. Returns 'created' | 'updated' | 'deleted' | 'skipped'.
     *
     * @throws OneCException after recording the failed attempt and its back-off
     */
    public function push(string $offerId, SyncTrigger $trigger = SyncTrigger::Event): string
    {
        $offer = Offer::withTrashed()->with(['company', 'items.product'])->find($offerId);

        if ($offer === null || ! self::isConfigured()) {
            return 'skipped';
        }

        $version = (int) $offer->sync_version;

        if ($offer->sync_state === null || ($offer->sync_state === SyncState::Synced && $offer->synced_version === $version)) {
            return 'skipped';
        }

        // Waiting for client verification (S4): a pending company is not a 1C counterparty yet. Approval pushes it.
        if (! $offer->trashed() && $offer->company !== null && ! $offer->company->isRegistrationApproved()) {
            return 'skipped';
        }

        // Waiting for the company in 1C (S4 QA D1): a website offer is never sent without its client's 1C id. It is
        // retried on the back-off (OffersPusher creates the company first) and never flagged for the wait.
        if ($offer->awaitsCompanyInOneC()) {
            $this->markWaitingForCompany($offer);

            return 'skipped';
        }

        $endpoint = OneCSyncType::Offers->endpoint();
        $externalId = $offer->external_1c_id;
        $operation = match (true) {
            $offer->trashed() => 'delete',
            blank($externalId) => 'create',
            default => 'update',
        };

        if ($operation === 'delete' && blank($externalId)) {
            // Never reached 1C: nothing to delete there.
            $this->markSynced($offer, $version, []);

            return 'skipped';
        }

        $target = match ($operation) {
            'create' => $endpoint,
            default => array_merge($endpoint, array_filter((array) ($endpoint[$operation] ?? []), fn (mixed $value): bool => $value !== null)),
        };

        if ($operation !== 'create' && (blank($endpoint[$operation]['method'] ?? null) || blank($endpoint[$operation]['path'] ?? null))) {
            return 'skipped';
        }

        $key = "offer:{$offer->id}:v{$version}";
        $payload = $operation === 'delete'
            ? OutboundPusher::mapOut(['external_1c_id' => $externalId, 'number' => $offer->number], (array) ($endpoint['delete']['fields'] ?? []))
            // The internal note never leaves the CRM (user, 2026-10-20).
            : DocumentPusher::documentPayload($offer, $endpoint, ['notes', 'public_code', 'is_public', 'offer_template_id', 'price_agreement_id',
                'sync_version', 'synced_version', 'sync_pending_since', 'sync_attempts', 'sync_next_attempt_at', 'archived_at'])
                + ['external_1c_id' => $externalId, 'archived' => $offer->isArchived()];

        $log = IntegrationLog::firstOrNew(['idempotency_key' => $key]);
        $log->fill([
            'system' => IntegrationSystem::OneC,
            'direction' => IntegrationDirection::Outbound,
            'operation' => 'offers.push',
            'entity_type' => $offer->getMorphClass(),
            'entity_id' => $offer->id,
            'status' => IntegrationLogStatus::Pending,
            'attempts' => (int) $log->attempts + 1,
            'trigger' => $trigger,
            'started_at' => now(),
            'request' => ['operation' => $operation, 'version' => $version],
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

            if ($operation !== 'delete' && filled($number) && is_scalar($number)) {
                $ids['external_1c_number'] = (string) $number;
            }
        } catch (OneCException $exception) {
            $this->markFailed($offer);
            $log->update(['status' => IntegrationLogStatus::Failed, 'error' => $exception->getMessage(), 'http_status' => $exception->httpStatus, 'finished_at' => now()]);

            throw $exception;
        }

        $this->markSynced($offer, $version, $ids);
        $log->update([
            'status' => IntegrationLogStatus::Success,
            'response' => $ids ?: null,
            'records_created' => $operation === 'create' ? 1 : 0,
            'records_updated' => $operation === 'create' ? 0 : 1,
            'finished_at' => now(),
        ]);

        return $operation === 'create' ? 'created' : ($operation === 'delete' ? 'deleted' : 'updated');
    }

    /**
     * Version $version is in 1C. The offer is synced only if nothing changed meanwhile; otherwise it stays
     * pending and the newer version's own push follows. The 1C id is only ever added, never cleared.
     *
     * @param  array<string, string>  $ids
     */
    private function markSynced(Offer $offer, int $version, array $ids): void
    {
        $synced = Offer::withTrashed()->whereKey($offer->id)->where('sync_version', $version)->toBase()->update($ids + [
            'sync_state' => SyncState::Synced->value,
            'synced_version' => $version,
            'synced_at' => now(),
            'sync_pending_since' => null,
            'sync_attempts' => 0,
            'sync_next_attempt_at' => null,
        ]);

        if ($synced === 0) {
            Offer::withTrashed()->whereKey($offer->id)->toBase()->update($ids + ['synced_version' => $version, 'synced_at' => now()]);
        }
    }

    /**
     * The company that website offers were waiting for now has its 1C id: they are due right away and pushed.
     */
    public function companyReady(int $companyId): void
    {
        $ids = Offer::query()
            ->where('company_id', $companyId)
            ->where('source', OfferSource::Website)
            ->whereIn('sync_state', [SyncState::Pending->value, SyncState::Failed->value])
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        Offer::whereKey($ids)->toBase()->update(['sync_attempts' => 0, 'sync_next_attempt_at' => now(), 'sync_pending_since' => now()]);

        if (self::isConfigured()) {
            $ids->each(fn (string $id) => PushOfferToOneC::dispatch($id)->afterCommit());
        }
    }

    /**
     * Back off like a failed push but stay pending: waiting for the company is not a sync problem. The 24 h clock
     * restarts each time, so it only counts once the company exists in 1C.
     */
    private function markWaitingForCompany(Offer $offer): void
    {
        $attempts = (int) Offer::withTrashed()->whereKey($offer->id)->value('sync_attempts') + 1;

        Offer::withTrashed()->whereKey($offer->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES[min($attempts, count(self::BACKOFF_MINUTES)) - 1]),
            'sync_pending_since' => now(),
        ]);
    }

    private function markFailed(Offer $offer): void
    {
        $fresh = Offer::withTrashed()->whereKey($offer->id)->first(['id', 'sync_attempts', 'sync_pending_since', 'sync_state']);
        $attempts = (int) $fresh->sync_attempts + 1;
        $delay = self::BACKOFF_MINUTES[min($attempts, count(self::BACKOFF_MINUTES)) - 1];
        $isProblem = $fresh->sync_pending_since instanceof Carbon && $fresh->sync_pending_since->lte(now()->subHours(self::PROBLEM_AFTER_HOURS));

        Offer::withTrashed()->whereKey($offer->id)->toBase()->update([
            'sync_attempts' => $attempts,
            'sync_next_attempt_at' => now()->addMinutes($delay),
            'sync_state' => $isProblem ? SyncState::Failed->value : ($fresh->sync_state?->value ?? SyncState::Pending->value),
        ]);
    }
}
