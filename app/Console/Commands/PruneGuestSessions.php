<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

#[Signature('sessions:prune-guests {--days=30 : Delete guest sessions idle for longer than this many days}')]
#[Description('Delete guest sessions (no signed-in user) idle for 30+ days; signed-in sessions are never touched (runs daily)')]
class PruneGuestSessions extends Command
{
    /**
     * Deleted in chunks of 1000 ids, so a large backlog never holds one long lock on the sessions table.
     */
    public function handle(): int
    {
        $cutoff = now()->subDays(max(1, (int) $this->option('days')))->getTimestamp();
        $deleted = 0;

        do {
            $ids = $this->sessions()
                ->whereNull('user_id')
                ->where('last_activity', '<', $cutoff)
                ->limit(1000)
                ->pluck('id');

            $deleted += $ids->isEmpty() ? 0 : $this->sessions()->whereIn('id', $ids)->whereNull('user_id')->delete();
        } while ($ids->count() === 1000);

        $this->info("Deleted {$deleted} guest session(s).");

        return self::SUCCESS;
    }

    private function sessions(): Builder
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }
}
