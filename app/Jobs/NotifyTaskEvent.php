<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskRecords;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\StaffNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * One task notice in Telegram (S15 T3, spec screen 15) through the login bot, in the recipient's language, only to a
 * user who still holds a staff role and has Telegram. Kinds: assigned, reassigned, remind (1 hour before due),
 * overdue (next 09:00), done (with the result), reopened, cancelled, due_changed. Never the description, never the
 * cancel / reopen reason; the linked record always as type + number (D22). Ids only; a reminder whose task is no
 * longer open / in progress (or now belongs to someone else) is dropped.
 */
class NotifyTaskEvent implements ShouldQueue
{
    use Localizable, Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    /**
     * @param  array<string, mixed>  $meta  due_changed: {old}
     */
    public function __construct(public int $taskId, public string $kind, public int $recipientId, public ?int $actorId = null, public array $meta = []) {}

    public function handle(BotApi $bot): void
    {
        $task = Task::with(['assignee', 'author'])->find($this->taskId);
        $recipient = User::query()->find($this->recipientId);

        if ($task === null || ! StaffNotice::canReceive($recipient) || ! $this->stillRelevant($task)) {
            return;
        }

        $locale = $recipient->preferredLocale();

        $this->withLocale($locale, function () use ($bot, $task, $recipient): void {
            StaffNotice::send($bot, $recipient, $this->text($task), self::url($task), __('tasks.telegram.open'));
        });
    }

    public function text(Task $task): string
    {
        $actor = $this->actorId === null ? null : User::query()->find($this->actorId);
        $due = StaffNotice::dateTime($task->due_at);
        $record = TaskRecords::label($task, null, telegram: true);
        $title = e($task->title);
        $lines = [];

        switch ($this->kind) {
            case 'assigned':
            case 'reassigned':
                $lines[] = '<b>'.e(__('tasks.telegram.'.$this->kind, ['title' => $task->title])).'</b>';
                $lines[] = e(__('tasks.telegram.due', ['due' => $due]));
                $lines[] = $record === null ? null : e(__('tasks.telegram.record', ['record' => $record['label']]));
                $lines[] = e(__('tasks.telegram.from', ['name' => $actor?->name ?? $task->author?->name ?? '—']));
                break;
            case 'remind':
            case 'overdue':
                $lines[] = '<b>'.e(__('tasks.telegram.'.$this->kind, ['title' => $task->title, 'due' => $due])).'</b>';
                $lines[] = $record === null ? null : e(__('tasks.telegram.record', ['record' => $record['label']]));
                break;
            case 'done':
                $lines[] = '<b>'.e(__('tasks.telegram.done', ['title' => $task->title, 'name' => $task->assignee?->name ?? '—'])).'</b>';
                $lines[] = filled($task->result_comment) ? e(__('tasks.telegram.result', ['result' => $task->result_comment])) : null;
                $lines[] = $record === null ? null : e(__('tasks.telegram.record', ['record' => $record['label']]));
                break;
            case 'reopened':
                $lines[] = '<b>'.e(__('tasks.telegram.reopened', ['title' => $task->title, 'name' => $task->assignee?->name ?? '—'])).'</b>';
                $lines[] = $record === null ? null : e(__('tasks.telegram.record', ['record' => $record['label']]));
                break;
            case 'cancelled':
                $lines[] = '<b>'.e(__('tasks.telegram.cancelled', ['title' => $task->title, 'name' => $actor?->name ?? '—'])).'</b>';
                $lines[] = $record === null ? null : e(__('tasks.telegram.record', ['record' => $record['label']]));
                break;
            case 'due_changed':
                $old = isset($this->meta['old']) ? StaffNotice::dateTime(Carbon::parse((string) $this->meta['old'])) : '—';
                $lines[] = '<b>'.e(__('tasks.telegram.due_changed', ['title' => $task->title])).'</b>';
                $lines[] = e($old.' → '.$due);
                $lines[] = $record === null ? null : e(__('tasks.telegram.record', ['record' => $record['label']]));
                break;
            default:
                $lines[] = $title;
        }

        return implode("\n", array_filter($lines, fn (?string $line): bool => $line !== null));
    }

    public static function url(Task $task): string
    {
        return Route::has('crm.tasks') ? route('crm.tasks', ['task' => $task->id]) : url('/crm/tasks?task='.$task->id);
    }

    /**
     * Status-driven kinds re-check the task when the job runs: reminders only for an open task still assigned to the
     * recipient; the others go as queued (they report what already happened).
     */
    private function stillRelevant(Task $task): bool
    {
        if (! in_array($this->kind, ['remind', 'overdue'], true)) {
            return true;
        }

        return in_array($task->status, [TaskStatus::Open, TaskStatus::InProgress], true) && (int) $task->assignee_id === $this->recipientId;
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Task notice failed after retries.', ['task_id' => $this->taskId, 'kind' => $this->kind, 'error' => $exception?->getMessage()]);
    }
}
