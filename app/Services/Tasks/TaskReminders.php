<?php

namespace App\Services\Tasks;

use App\Jobs\NotifyTaskEvent;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Task reminders (S15 T3, review §3.5): the 1-hour reminder (tasks:remind, every 5 minutes) and the overdue notice
 * (tasks:notify-overdue, daily 09:00 Tashkent), each once per due: the marker is set under the row lock before the
 * job is queued, and a due change or a reopen clears it. Self-assigned tasks get both; a task created or moved less
 * than an hour before its due has its reminder marker set at once (TaskWorkflow).
 */
class TaskReminders
{
    public function remindDueSoon(?Carbon $now = null): int
    {
        $now ??= now();
        $until = $now->copy()->addMinutes((int) config('crm.tasks.remind_minutes', 60));

        return $this->each(
            Task::query()->active()->whereNull('remind_sent_at')->where('due_at', '>', $now)->where('due_at', '<=', $until),
            'remind_sent_at', 'remind', $now,
            fn (Task $task): bool => $task->due_at->gt($now) && $task->due_at->lte($until),
        );
    }

    public function notifyOverdue(?Carbon $now = null): int
    {
        $now ??= now();

        return $this->each(
            Task::query()->active()->whereNull('overdue_notified_at')->where('due_at', '<', $now),
            'overdue_notified_at', 'overdue', $now,
            fn (Task $task): bool => $task->due_at->lt($now),
        );
    }

    /**
     * @param  Builder<Task>  $query
     * @param  callable(Task): bool  $stillDue
     */
    private function each(Builder $query, string $marker, string $kind, Carbon $now, callable $stillDue): int
    {
        $queued = 0;

        foreach ($query->orderBy('id')->pluck('id') as $id) {
            $queued += DB::transaction(function () use ($id, $marker, $kind, $now, $stillDue): int {
                $task = Task::query()->whereKey($id)->lockForUpdate()->first();

                if ($task === null || ! $task->isActive() || $task->getAttribute($marker) !== null || ! $stillDue($task)) {
                    return 0;
                }

                $task->forceFill([$marker => $now])->save();

                if ($task->assignee_id !== null) {
                    NotifyTaskEvent::dispatch($task->id, $kind, (int) $task->assignee_id)->afterCommit();
                }

                return 1;
            });
        }

        return $queued;
    }
}
