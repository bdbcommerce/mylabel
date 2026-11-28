<?php

namespace App\Services\Tasks;

use App\Enums\DocumentHistoryEvent;
use App\Enums\TaskStatus;
use App\Jobs\NotifyTaskEvent;
use App\Models\Task;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The only writer of tasks (S15 T1–T3, review §3, spec §1): open → in_progress (Start, assignee only) → done
 * (assignee, author, admin; optional result) ; open / in_progress → cancelled (author, admin; reason); done /
 * cancelled → open (author, assignee, admin; reason; a passed due needs a new one, user Q-C). Edit and reassign: author
 * or admin while open / in progress. Every command authorises itself (TaskPolicy), locks the row, re-checks the status
 * and writes one history row; notices go after commit (NotifyTaskEvent), never to the actor, never the description or
 * the cancel / reopen reason. A task never changes its linked record. Tasks are never deleted.
 */
class TaskWorkflow
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * @param  array{title: string, description?: ?string, assignee_id?: ?int, due_date?: mixed, due_time?: ?string, record_type?: ?string, record_id?: mixed}  $data
     *
     * @throws TransitionNotAllowed
     */
    public function create(User $actor, array $data): Task
    {
        Gate::forUser($actor)->authorize('create', Task::class);
        $title = self::title($data['title'] ?? null);
        $assignee = self::assignee($data['assignee_id'] ?? null, $actor);
        $due = TaskDue::parse($data['due_date'] ?? null, $data['due_time'] ?? null);
        $record = TaskRecords::forLink($data['record_type'] ?? null, $data['record_id'] ?? null, $actor);

        return DB::transaction(function () use ($actor, $data, $title, $assignee, $due, $record): Task {
            $task = Task::create([
                'title' => $title,
                'description' => self::description($data['description'] ?? null),
                'assignee_id' => $assignee->id,
                'author_id' => $actor->id,
                'due_at' => $due,
                'taskable_type' => $record?->getMorphClass(),
                'taskable_id' => $record === null ? null : (string) $record->getKey(),
                'status' => TaskStatus::Open,
                // Created less than the reminder lead before the due: no 1-hour reminder (the assignment notice covers it).
                'remind_sent_at' => self::withinReminder($due) ? now() : null,
            ]);

            $this->history->record($task, null, TaskStatus::Open, $actor);
            $this->notify($task, 'assigned', $assignee->id, $actor);

            return $task;
        });
    }

    /**
     * Edit title, description, due, assignee and the linked record (author or admin, open / in progress). Logged:
     * edited {fields}, due_changed {old, new} (markers reset, "Muddat oʻzgardi" to the assignee), reassigned {old, new}
     * ("Vazifa sizga oʻtkazildi" to the new assignee). Keys left out are not changed.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws TransitionNotAllowed
     */
    public function update(Task $task, User $actor, array $data): Task
    {
        Gate::forUser($actor)->authorize('update', $task);

        return DB::transaction(function () use ($task, $actor, $data): Task {
            $locked = $this->lock($task, [TaskStatus::Open, TaskStatus::InProgress]);
            $edited = [];

            if (array_key_exists('title', $data) && ($title = self::title($data['title'])) !== $locked->title) {
                $locked->title = $title;
                $edited[] = 'title';
            }

            if (array_key_exists('description', $data) && ($description = self::description($data['description'])) !== $locked->description) {
                $locked->description = $description;
                $edited[] = 'description';
            }

            if (array_key_exists('record_type', $data) || array_key_exists('record_id', $data)) {
                $record = TaskRecords::forLink($data['record_type'] ?? null, $data['record_id'] ?? null, $actor);
                $type = $record?->getMorphClass();
                $id = $record === null ? null : (string) $record->getKey();

                if ($type !== $locked->taskable_type || $id !== $locked->taskable_id) {
                    $locked->forceFill(['taskable_type' => $type, 'taskable_id' => $id]);
                    $edited[] = 'record';
                }
            }

            $locked->save();

            if ($edited !== []) {
                $this->history->event($locked, $locked->status, DocumentHistoryEvent::Edited, $actor, null, null, ['fields' => $edited]);
            }

            $reassigned = false;

            if (array_key_exists('assignee_id', $data) && (int) $data['assignee_id'] !== (int) $locked->assignee_id) {
                $this->changeAssignee($locked, $actor, self::assignee($data['assignee_id'], $actor));
                $reassigned = true;
            }

            if (array_key_exists('due_date', $data) || array_key_exists('due_at', $data)) {
                // An unchanged (even passed) due is fine; a changed one must be ahead.
                $due = TaskDue::parse($data['due_at'] ?? $data['due_date'], $data['due_time'] ?? null, mustBeFuture: false);

                if (! $due->equalTo($locked->due_at)) {
                    TaskDue::parse($data['due_at'] ?? $data['due_date'], $data['due_time'] ?? null);
                    // The new assignee's "moved to you" notice already carries the due.
                    $this->moveDue($locked, $actor, $due, notify: ! $reassigned);
                }
            }

            return $locked;
        });
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function reassign(Task $task, User $actor, int $assigneeId): Task
    {
        Gate::forUser($actor)->authorize('reassign', $task);

        return DB::transaction(function () use ($task, $actor, $assigneeId): Task {
            $locked = $this->lock($task, [TaskStatus::Open, TaskStatus::InProgress]);

            if ($assigneeId === (int) $locked->assignee_id) {
                throw TransitionNotAllowed::on('assignee_id', __('tasks.errors.same_assignee'));
            }

            $this->changeAssignee($locked, $actor, self::assignee($assigneeId, $actor));

            return $locked;
        });
    }

    /**
     * open → in_progress: the assignee only.
     *
     * @throws TransitionNotAllowed
     */
    public function start(Task $task, User $actor): Task
    {
        Gate::forUser($actor)->authorize('start', $task);

        return DB::transaction(function () use ($task, $actor): Task {
            $locked = $this->lock($task, [TaskStatus::Open]);
            $locked->update(['status' => TaskStatus::InProgress]);
            $this->history->record($locked, TaskStatus::Open, TaskStatus::InProgress, $actor);

            return $locked;
        });
    }

    /**
     * open / in_progress → done, with an optional result (sent to the author when the author isn't the assignee and
     * didn't close it themselves).
     *
     * @throws TransitionNotAllowed
     */
    public function complete(Task $task, User $actor, ?string $result = null): Task
    {
        Gate::forUser($actor)->authorize('complete', $task);
        $result = self::description($result, 2000);

        return DB::transaction(function () use ($task, $actor, $result): Task {
            $locked = $this->lock($task, [TaskStatus::Open, TaskStatus::InProgress]);
            $from = $locked->status;
            $locked->update(['status' => TaskStatus::Done, 'completed_at' => now(), 'completed_by' => $actor->id, 'result_comment' => $result]);
            $this->history->record($locked, $from, TaskStatus::Done, $actor, $result);

            if ($locked->author_id !== null && (int) $locked->author_id !== (int) $locked->assignee_id) {
                $this->notify($locked, 'done', (int) $locked->author_id, $actor);
            }

            return $locked;
        });
    }

    /**
     * open / in_progress → cancelled (author, admin), reason required; the assignee is told (without the reason).
     *
     * @throws TransitionNotAllowed
     */
    public function cancel(Task $task, User $actor, string $reason): Task
    {
        Gate::forUser($actor)->authorize('cancel', $task);
        $reason = self::description($reason, 1000) ?? throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));

        return DB::transaction(function () use ($task, $actor, $reason): Task {
            $locked = $this->lock($task, [TaskStatus::Open, TaskStatus::InProgress]);
            $from = $locked->status;
            $locked->update(['status' => TaskStatus::Cancelled, 'cancel_reason' => $reason]);
            $this->history->record($locked, $from, TaskStatus::Cancelled, $actor, $reason);
            $this->notify($locked, 'cancelled', (int) $locked->assignee_id, $actor);

            return $locked;
        });
    }

    /**
     * done / cancelled → open (author, assignee, admin), reason required; reminder markers reset. A due that has
     * passed needs $newDue (reopenNeedsNewDue()). Reopened by the assignee → the author is told.
     *
     * @throws TransitionNotAllowed
     */
    public function reopen(Task $task, User $actor, string $reason, mixed $newDueDate = null, ?string $newDueTime = null): Task
    {
        Gate::forUser($actor)->authorize('reopen', $task);
        $reason = self::description($reason, 1000) ?? throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
        $newDue = blank($newDueDate) ? null : TaskDue::parse($newDueDate, $newDueTime);

        return DB::transaction(function () use ($task, $actor, $reason, $newDue): Task {
            $locked = $this->lock($task, [TaskStatus::Done, TaskStatus::Cancelled]);

            if ($newDue === null && self::reopenNeedsNewDue($locked)) {
                throw TransitionNotAllowed::on('due_date', __('tasks.errors.reopen_new_due'));
            }

            $from = $locked->status;
            $oldDue = $locked->due_at->copy();
            $due = $newDue ?? $locked->due_at;

            $locked->update([
                'status' => TaskStatus::Open, 'due_at' => $due, 'completed_at' => null, 'completed_by' => null,
                'result_comment' => null, 'cancel_reason' => null,
                'remind_sent_at' => self::withinReminder($due) ? now() : null, 'overdue_notified_at' => null,
            ]);
            $this->history->record($locked, $from, TaskStatus::Open, $actor, $reason, null,
                $newDue !== null && ! $newDue->equalTo($oldDue) ? ['old_due' => $oldDue->toIso8601String(), 'new_due' => $newDue->toIso8601String()] : null,
                DocumentHistoryEvent::Reopened);

            if ((int) $actor->id === (int) $locked->assignee_id && $locked->author_id !== null && (int) $locked->author_id !== (int) $locked->assignee_id) {
                $this->notify($locked, 'reopened', (int) $locked->author_id, $actor);
            }

            return $locked;
        });
    }

    /**
     * User decision Q-C (2026-11-28): reopening a task whose due has passed requires a new due date. One isolated
     * guard, so it is easy to switch off.
     */
    public static function reopenNeedsNewDue(Task $task): bool
    {
        return $task->due_at->lte(now());
    }

    /**
     * Who may be assigned: any user holding a staff role (never customers / suppliers, never a user with no role left).
     */
    public static function assignee(mixed $assigneeId, User $actor): User
    {
        if (blank($assigneeId) || (int) $assigneeId === $actor->id) {
            if (! $actor->isStaff()) {
                throw TransitionNotAllowed::on('assignee_id', __('tasks.errors.assignee_not_staff'));
            }

            return $actor;
        }

        $user = User::query()->find((int) $assigneeId);

        if ($user === null || ! $user->isStaff()) {
            throw TransitionNotAllowed::on('assignee_id', __('tasks.errors.assignee_not_staff'));
        }

        return $user;
    }

    private function moveDue(Task $task, User $actor, Carbon $due, bool $notify = true): void
    {
        $old = $task->due_at->copy();
        $task->update([
            'due_at' => $due,
            // Moved less than the reminder lead before the new due: no 1-hour reminder (the due-change notice covers it).
            'remind_sent_at' => self::withinReminder($due) ? now() : null,
            'overdue_notified_at' => null,
        ]);
        $this->history->event($task, $task->status, DocumentHistoryEvent::DueChanged, $actor, null, null, [
            'old' => $old->toIso8601String(), 'new' => $due->toIso8601String(),
        ]);
        if ($notify) {
            $this->notify($task, 'due_changed', (int) $task->assignee_id, $actor, ['old' => $old->toIso8601String()]);
        }
    }

    private function changeAssignee(Task $task, User $actor, User $assignee): void
    {
        $old = $task->assignee_id;
        $task->update([
            'assignee_id' => $assignee->id,
            // The reassignment notice covers a due less than the reminder lead away.
            'remind_sent_at' => $task->remind_sent_at ?? (self::withinReminder($task->due_at) ? now() : null),
        ]);
        $this->history->event($task, $task->status, DocumentHistoryEvent::Reassigned, $actor, null, null, ['old' => $old, 'new' => $assignee->id]);
        $this->notify($task, 'reassigned', $assignee->id, $actor);
    }

    /**
     * Queue a notice after commit, never to the actor themselves (self-assigned tasks get no assignment notice).
     *
     * @param  array<string, mixed>  $meta
     */
    private function notify(Task $task, string $kind, int $recipientId, User $actor, array $meta = []): void
    {
        if ($recipientId === 0 || $recipientId === $actor->id) {
            return;
        }

        NotifyTaskEvent::dispatch($task->id, $kind, $recipientId, $actor->id, $meta)->afterCommit();
    }

    /**
     * @param  list<TaskStatus>  $statuses
     *
     * @throws TransitionNotAllowed
     */
    private function lock(Task $task, array $statuses): Task
    {
        $locked = Task::query()->whereKey($task->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('tasks.errors.changed'));
        }

        if (! in_array($locked->status, $statuses, true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
        }

        return $locked;
    }

    private static function withinReminder(Carbon $due): bool
    {
        return $due->lte(now()->addMinutes((int) config('crm.tasks.remind_minutes', 60)));
    }

    /**
     * @throws TransitionNotAllowed
     */
    private static function title(mixed $title): string
    {
        $title = trim((string) $title);

        if ($title === '') {
            throw TransitionNotAllowed::on('title', __('tasks.errors.title_required'));
        }

        return mb_substr($title, 0, 255);
    }

    private static function description(mixed $text, int $max = 5000): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /**
     * For a record page: the morph pair of $record.
     *
     * @return array{type: string, id: string}
     */
    public static function morphOf(Model $record): array
    {
        return ['type' => $record->getMorphClass(), 'id' => (string) $record->getKey()];
    }
}
