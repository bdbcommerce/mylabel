<?php

namespace App\Console\Commands;

use App\Jobs\BuildPartnerFeed;
use App\Models\PartnerFeed;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('partner-feeds:rebuild')]
#[Description('Queue a rebuild of every partner price API file, one job per partner company (runs daily at 06:00)')]
class RebuildPartnerFeeds extends Command
{
    public function handle(): int
    {
        $queued = 0;

        PartnerFeed::query()->select('id')->orderBy('id')->chunkById(500, function ($feeds) use (&$queued): void {
            foreach ($feeds as $feed) {
                BuildPartnerFeed::dispatch($feed->id);
                $queued++;
            }
        });

        $this->info("Queued {$queued} partner file rebuild(s).");

        return self::SUCCESS;
    }
}
