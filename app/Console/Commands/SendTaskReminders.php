<?php

namespace App\Console\Commands;

use App\Services\Tasks\TaskReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tasks:remind')]
#[Description('Send the 1-hour reminder of open tasks to their assignees (runs every 5 minutes)')]
class SendTaskReminders extends Command
{
    public function handle(TaskReminders $reminders): int
    {
        $queued = $reminders->remindDueSoon();
        $this->info("Queued {$queued} task reminder(s).");

        return self::SUCCESS;
    }
}
