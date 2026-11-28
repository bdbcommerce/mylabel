<?php

namespace App\Console\Commands;

use App\Services\Tenders\TenderReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tenders:remind')]
#[Description('Send due tender deadline reminders (3 days / 1 day / 3 hours before, preparing only; runs every 5 minutes)')]
class SendTenderReminders extends Command
{
    public function handle(TenderReminders $reminders): int
    {
        $queued = $reminders->run();
        $this->info("Queued {$queued} tender reminder(s).");

        return self::SUCCESS;
    }
}
