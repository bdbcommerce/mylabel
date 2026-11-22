<?php

namespace App\Services\EDocuments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EDocumentStatus;
use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\SyncTrigger;
use App\Models\ClientInvoice;
use App\Models\EDocument;
use App\Models\IntegrationLog;
use App\Models\SyncCursor;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * The e-document poll (S13b Q6), every 15 minutes while an operator is configured:
 *  1. discovery per operator: our outgoing documents changed since its cursor (first run: import_from, else today
 *     minus tracking_days) → EDocumentImporter; the cursor (sync_cursors, system e_documents) moves only after every
 *     document of the call was saved, so a failed one is read again next time (the import is idempotent);
 *  2. refresh: only documents still waiting and tracked; older than tracking_days (from the operator's sent date) →
 *     tracking stopped (a flag + history row), else read once by id;
 *  3. unmatched documents of the tracking window are matched again (a host may get its 1C number later).
 * One integration_logs row per run (operation sync.e_documents). "Check now" (checkHost) reads a host's waiting
 * documents once without restarting the 60 days. Tokens never reach a log.
 */
class EDocumentSync
{
    public const OPERATION = 'sync.e_documents';

    public const CHECK_OPERATION = 'check.e_documents';

    public function __construct(
        private EDocumentDrivers $drivers,
        private EDocumentImporter $importer,
        private EDocumentMatcher $matcher,
        private StatusRecorder $history,
    ) {}

    /**
     * An operator has credentials: the poll runs (and reports a broken mapping in its log).
     */
    public function isConfigured(): bool
    {
        return $this->drivers->withCredentials() !== [];
    }

    public function run(SyncTrigger $trigger = SyncTrigger::Schedule, ?User $user = null): IntegrationLog
    {
        $log = $this->startLog(self::OPERATION, $trigger, $user);
        $counts = ['created' => 0, 'updated' => 0, 'failed' => 0];
        $errors = [];
        $driverFailures = 0;
        $drivers = $this->drivers->withCredentials();

        if ($drivers === []) {
            return $this->finishLog($log, IntegrationLogStatus::Failed, $counts, [__('e_documents.errors.none_configured')]);
        }

        foreach ($drivers as $driver) {
            $cursorRow = SyncCursor::firstOrNew(['system' => IntegrationSystem::EDocuments, 'entity' => $driver->operator()]);

            // An incomplete mapping is reported, never called (user 2026-11-22: a clear error, not a crash).
            if (($problems = $driver->mappingProblems()) !== []) {
                $driverFailures++;
                $errors[] = $message = __('e_documents.mapping.incomplete', ['operator' => $driver->label(), 'problems' => implode('; ', $problems)]);
                $cursorRow->fill(['last_error' => $message])->save();

                continue;
            }

            try {
                $page = $driver->changedSince($cursorRow->cursor, self::firstRunSince());
            } catch (Throwable $exception) {
                $driverFailures++;
                $errors[] = $message = $this->errorText($exception);
                $cursorRow->fill(['last_error' => $message])->save();

                continue;
            }

            $failedHere = 0;

            foreach ($page->documents as $data) {
                $failedHere += $this->importOne($driver->operator(), $data, $counts, $errors) ? 0 : 1;
            }

            $cursorRow->fill([
                'cursor' => $failedHere === 0 ? ($page->nextCursor ?? $cursorRow->cursor) : $cursorRow->cursor,
                'last_synced_at' => $log->started_at,
                'last_error' => $failedHere === 0 ? null : __('e_documents.errors.records_failed', ['count' => $failedHere]),
            ])->save();
        }

        $this->refreshTracked($counts, $errors);
        $this->rematch();

        $status = $driverFailures === count($drivers) ? IntegrationLogStatus::Failed : IntegrationLogStatus::Success;

        return $this->finishLog($log, $status, $counts, $errors);
    }

    /**
     * "Check now" on a client invoice or delivery (finance, admin): each waiting document of the host (an invoice also
     * reads its delivery's) is read once. A stopped document stays stopped unless the operator now gives a final status.
     *
     * @return array{checked: int, changed: int, failed: int}
     */
    public function checkHost(Model $host, User $user): array
    {
        $log = $this->startLog(self::CHECK_OPERATION, SyncTrigger::Manual, $user, $host);
        $counts = ['created' => 0, 'updated' => 0, 'failed' => 0];
        $errors = [];
        $documents = self::documentsOf($host)->where('status', EDocumentStatus::Waiting);

        foreach ($documents as $document) {
            $this->readOne($document, $counts, $errors);
        }

        $this->finishLog($log, $counts['failed'] > 0 && $counts['updated'] === 0 ? IntegrationLogStatus::Failed : IntegrationLogStatus::Success, $counts, $errors);

        return ['checked' => $documents->count(), 'changed' => $counts['updated'], 'failed' => $counts['failed']];
    }

    /**
     * Every e-document shown for a host: its own, and for a client invoice also its delivery's (Q7: the delivery's
     * e-faktura shows on its invoice too).
     *
     * @return Collection<int, EDocument>
     */
    public static function documentsOf(Model $host): Collection
    {
        return EDocument::query()
            ->where(function ($query) use ($host): void {
                $query->where(fn ($query) => $query->where('linkable_type', $host->getMorphClass())->where('linkable_id', $host->getKey()));

                if ($host instanceof ClientInvoice && $host->delivery_id !== null) {
                    $query->orWhere(fn ($query) => $query->where('linkable_type', 'delivery')->where('linkable_id', $host->delivery_id));
                }
            })
            ->get();
    }

    public static function trackingDays(): int
    {
        return max(1, (int) config('services.e_documents.tracking_days', 60));
    }

    private static function firstRunSince(): CarbonImmutable
    {
        $from = config('services.e_documents.import_from');

        return filled($from) ? CarbonImmutable::parse($from)->startOfDay() : now()->toImmutable()->subDays(self::trackingDays())->startOfDay();
    }

    /**
     * @param  array{created: int, updated: int, failed: int}  $counts
     * @param  list<string>  $errors
     */
    private function refreshTracked(array &$counts, array &$errors): void
    {
        $limit = now()->subDays(self::trackingDays());

        EDocument::query()->tracked()->chunkById(200, function ($documents) use ($limit, &$counts, &$errors): void {
            foreach ($documents as $document) {
                if (($document->sent_at ?? $document->document_date ?? $document->created_at)->lt($limit)) {
                    $document->update(['tracking_stopped_at' => now()]);
                    $this->history->event($document, $document->status, DocumentHistoryEvent::EDocumentTrackingStopped, null, meta: ['days' => self::trackingDays()]);

                    continue;
                }

                $this->readOne($document, $counts, $errors);
            }
        });
    }

    private function rematch(): void
    {
        EDocument::query()->unmatched()
            ->where('status', '!=', EDocumentStatus::Cancelled)
            ->where('created_at', '>=', now()->subDays(self::trackingDays()))
            ->chunkById(200, function ($documents): void {
                foreach ($documents as $document) {
                    $this->matcher->match($document);
                }
            });
    }

    /**
     * Read one stored document again from an operator that relays it.
     *
     * @param  array{created: int, updated: int, failed: int}  $counts
     * @param  list<string>  $errors
     */
    private function readOne(EDocument $document, array &$counts, array &$errors): void
    {
        // The operator the row was first read from goes first, then the others relaying it.
        $refs = [$document->operator => $document->operator_document_id] + ($document->operator_refs ?? []);

        foreach ($refs as $operatorName => $operatorId) {
            $operator = (string) $operatorName;
            $driver = $this->drivers->for($operator);

            if ($driver === null) {
                continue;
            }

            try {
                $data = $driver->find((string) $operatorId);
            } catch (Throwable $exception) {
                $counts['failed']++;
                $errors[] = $this->errorText($exception);

                return;
            }

            if ($data === null) {
                $document->update(['last_checked_at' => now()]);

                return;
            }

            $this->importOne($operator, $data, $counts, $errors);

            return;
        }
    }

    /**
     * @param  array{created: int, updated: int, failed: int}  $counts
     * @param  list<string>  $errors
     */
    private function importOne(string $operator, EDocumentData $data, array &$counts, array &$errors): bool
    {
        try {
            $result = $this->importer->import($operator, $data);
        } catch (Throwable $exception) {
            report($exception);
            $counts['failed']++;
            $errors[] = __('e_documents.errors.record', ['number' => $data->number, 'message' => Str::limit($exception->getMessage(), 200)]);

            return false;
        }

        if ($result['created']) {
            $counts['created']++;
        } elseif ($result['changed']) {
            $counts['updated']++;
        }

        if (! $data->statusKnown) {
            $errors[] = __('e_documents.errors.unknown_status', ['number' => $data->number, 'status' => $data->rawStatus ?? '—']);
        }

        return true;
    }

    private function errorText(Throwable $exception): string
    {
        if ($exception instanceof EDocumentException) {
            return $exception->getMessage();
        }

        report($exception);

        return __('e_documents.errors.unexpected', ['message' => Str::limit($exception->getMessage(), 200)]);
    }

    private function startLog(string $operation, SyncTrigger $trigger, ?User $user, ?Model $host = null): IntegrationLog
    {
        return IntegrationLog::create([
            'system' => IntegrationSystem::EDocuments,
            'direction' => IntegrationDirection::Inbound,
            'operation' => $operation,
            'entity_type' => $host?->getMorphClass(),
            'entity_id' => $host?->getKey(),
            'idempotency_key' => 'e_documents:'.Str::ulid(),
            'status' => IntegrationLogStatus::Pending,
            'attempts' => 1,
            'trigger' => $trigger,
            'triggered_by' => $user?->id,
            'started_at' => now(),
        ]);
    }

    /**
     * @param  array{created: int, updated: int, failed: int}  $counts
     * @param  list<string>  $errors
     */
    private function finishLog(IntegrationLog $log, IntegrationLogStatus $status, array $counts, array $errors): IntegrationLog
    {
        $log->update([
            'status' => $status,
            'records_created' => $counts['created'],
            'records_updated' => $counts['updated'],
            'records_failed' => $counts['failed'],
            'error' => $errors === [] ? null : Str::limit(implode("\n", array_unique($errors)), 4000),
            'finished_at' => now(),
        ]);

        return $log;
    }
}
