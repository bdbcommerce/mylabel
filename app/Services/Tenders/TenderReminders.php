<?php

namespace App\Services\Tenders;

use App\Enums\TenderStatus;
use App\Jobs\NotifyManagerOfTenderDeadline;
use App\Models\Tender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deadline reminders (S15 Q4, review §1.5): Telegram to the tender's manager 3 days, 1 day and 3 hours before the
 * deadline, only while preparing. Run every 5 minutes (tenders:remind). Only the latest threshold that is due is sent;
 * earlier ones that were missed are marked and skipped (a tender created 2 h before its deadline gets only the 3-hour
 * notice). A deadline edit clears the markers of thresholds that are ahead again (replan()); passed ones stay.
 * Markers are set even when the manager has no Telegram or no staff role (nothing to re-send later).
 */
class TenderReminders
{
    /**
     * Threshold key => marker column.
     */
    public const MARKERS = ['3d' => 'reminded_3d_at', '1d' => 'reminded_1d_at', '3h' => 'reminded_3h_at'];

    /**
     * Send what is due now. Returns how many notices were queued.
     */
    public function run(?Carbon $now = null): int
    {
        $now ??= now();
        $longest = max(self::hours());
        $queued = 0;

        Tender::query()
            ->where('status', TenderStatus::Preparing)
            ->where('deadline_at', '>', $now)
            ->where('deadline_at', '<=', $now->copy()->addHours($longest))
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $id) use ($now, &$queued): void {
                $queued += $this->remind($id, $now) ? 1 : 0;
            });

        return $queued;
    }

    /**
     * Clear the markers of thresholds whose time is in the future again (after a deadline change). The caller saves
     * inside its own transaction.
     */
    public function replan(Tender $tender, ?Carbon $now = null): void
    {
        $now ??= now();
        $changes = [];

        foreach (self::hours() as $key => $hours) {
            if ($tender->deadline_at->copy()->subHours($hours)->gt($now)) {
                $changes[self::MARKERS[$key]] = null;
            }
        }

        if ($changes !== []) {
            $tender->forceFill($changes)->save();
        }
    }

    /**
     * The latest due threshold for this deadline at $now, or null when none is due (or the deadline has passed).
     */
    public static function dueThreshold(Carbon $deadline, Carbon $now): ?string
    {
        if (! $deadline->gt($now)) {
            return null;
        }

        $due = null;

        foreach (self::hours() as $key => $hours) {
            if ($deadline->copy()->subHours($hours)->lte($now) && ($due === null || $hours < self::hours()[$due])) {
                $due = $key;
            }
        }

        return $due;
    }

    /**
     * @return array<string, int>
     */
    public static function hours(): array
    {
        return array_map('intval', (array) config('crm.tenders.reminder_hours', ['3d' => 72, '1d' => 24, '3h' => 3]));
    }

    private function remind(int $tenderId, Carbon $now): bool
    {
        return DB::transaction(function () use ($tenderId, $now): bool {
            $tender = Tender::query()->whereKey($tenderId)->lockForUpdate()->first();

            if ($tender === null || $tender->status !== TenderStatus::Preparing) {
                return false;
            }

            $due = self::dueThreshold($tender->deadline_at, $now);

            if ($due === null || $tender->getAttribute(self::MARKERS[$due]) !== null) {
                return false;
            }

            // The due threshold and every longer one (missed, skipped) are marked at once.
            $marks = [];

            foreach (self::hours() as $key => $hours) {
                if ($hours >= self::hours()[$due] && $tender->getAttribute(self::MARKERS[$key]) === null) {
                    $marks[self::MARKERS[$key]] = $now;
                }
            }

            $tender->forceFill($marks)->save();
            NotifyManagerOfTenderDeadline::dispatch($tender->id, $due)->afterCommit();

            return true;
        });
    }
}
