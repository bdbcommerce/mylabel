<?php

namespace App\Services\OneC;

use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncTrigger;
use App\Models\IntegrationLog;
use App\Models\SyncCursor;
use App\Models\User;
use App\Services\System\SecretScrubber;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs one 1C data type and records it: an integration_logs row per run (trigger, start/end, status, counts,
 * error, a unique idempotency key) and, only after the handler's data has committed, the type's sync_cursors row.
 * A failed run stores its error on the cursor row but never moves the cursor.
 */
class SyncRunner
{
    public function run(OneCSyncType $type, SyncTrigger $trigger, ?User $user = null, ?string $subjectId = null): IntegrationLog
    {
        $cursorRow = SyncCursor::firstOrNew(['system' => IntegrationSystem::OneC, 'entity' => $type->value]);

        $log = IntegrationLog::create([
            'system' => IntegrationSystem::OneC,
            'direction' => $type->direction(),
            'operation' => $type->operation(),
            'entity_type' => $subjectId !== null ? match ($type) {
                OneCSyncType::CompanyCreate => 'company',
                OneCSyncType::SalesContracts => 'sales_contract',
                OneCSyncType::Orders => 'order',
                OneCSyncType::Deliveries => 'delivery',
                default => 'offer',
            } : null,
            'entity_id' => $subjectId,
            'idempotency_key' => "1c:{$type->value}:".Str::ulid(),
            'status' => IntegrationLogStatus::Pending,
            'attempts' => 1,
            'trigger' => $trigger,
            'triggered_by' => $user?->id,
            'started_at' => now(),
            'request' => array_filter(['cursor' => $cursorRow->cursor, 'subject' => $subjectId]),
        ]);

        try {
            if (! $type->isConfigured()) {
                throw new OneCException(__('crm.sync.errors.not_configured'));
            }

            /** @var Handlers\SyncHandler $handler */
            $handler = app($type->handler());
            // The handler commits its own data before returning; nothing below runs if it throws.
            $result = $handler->run($type->endpoint(), $cursorRow->cursor, $subjectId);
        } catch (Throwable $exception) {
            // Scrubbed before it is stored anywhere (S16 QA fix 1): the log row and the cursor's last error.
            $message = (string) SecretScrubber::text($exception instanceof OneCException ? $exception->getMessage() : __('crm.sync.errors.unexpected', ['message' => Str::limit($exception->getMessage(), 300)]));

            $log->update([
                'status' => IntegrationLogStatus::Failed,
                'http_status' => $exception instanceof OneCException ? $exception->httpStatus : null,
                'error' => $message,
                'finished_at' => now(),
            ]);

            $cursorRow->fill(['last_error' => $message])->save();

            if (! $exception instanceof OneCException) {
                report($exception);
            }

            return $log;
        }

        $log->update([
            'status' => IntegrationLogStatus::Success,
            'records_created' => $result->created,
            'records_updated' => $result->updated,
            'records_failed' => $result->failed,
            'error' => $result->errors === [] ? null : implode("\n", $result->errors),
            // S16: extra counts and run warnings (e.g. products archived / restored, unknown units, the safety stop).
            'response' => array_filter(['cursor' => $result->nextCursor, 'counts' => $result->extra ?: null, 'warnings' => $result->warnings ?: null]),
            'finished_at' => now(),
        ]);

        $cursorRow->fill([
            'cursor' => $result->nextCursor ?? $cursorRow->cursor,
            'last_synced_at' => $log->started_at,
            'last_error' => null,
        ])->save();

        return $log;
    }
}
