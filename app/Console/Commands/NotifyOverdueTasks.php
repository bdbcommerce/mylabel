<?php

namespace App\Console\Commands;

use App\Services\Tasks\TaskReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('tasks:notify-overdue')]
#[Description('Tell assignees once about their overdue open tasks (runs daily at 09:00 Tashkent)')]
class NotifyOverdueTasks extends Command
{
    public function handle(TaskReminders $reminders): int
    {
        $queued = $reminders->notifyOverdue();
        $this->info("Queued {$queued} overdue notice(s).");

        return self::SUCCESS;
    }
}
