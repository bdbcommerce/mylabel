<?php

namespace App\Services\Tasks;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use App\Services\Tenders\TenderQueues;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Counts, chips and record-page data for tasks (S15 T3, review Q1 / §3.4, spec D15 / D33).
 *  - badge: the viewer's own open / in-progress tasks due today (Tashkent) or overdue, amber when any is overdue; an
 *    admin also counts the active tasks of assignees with no staff role ("Assignee inactive"), once.
 *  - forRecord: anyone who can open the record sees its tasks as title, assignee, due and status plus the open count;
 *    the description and the commands only for the assignee, the author and an admin (details flag).
 */
class TaskQueues
{
    /**
     * @return array{count: int, overdue: bool}
     */
    public static function badge(User $user): array
    {
        if (! $user->can('tasks.view')) {
            return ['count' => 0, 'overdue' => false];
        }

        $query = Task::query()->active()->where(function (Builder $query) use ($user): void {
            $query->where(fn (Builder $own) => $own->where('assignee_id', $user->id)->where('due_at', '<=', now()->endOfDay()));

            if ($user->hasRole('admin')) {
                $query->orWhere(fn (Builder $inactive) => self::assigneeInactive($inactive));
            }
        });

        return [
            'count' => (clone $query)->count(),
            'overdue' => (clone $query)->where('due_at', '<', now())->exists(),
        ];
    }

    /**
     * Open / in-progress tasks whose assignee is missing or holds no staff role (admin chip).
     *
     * @param  Builder<Task>  $query
     */
    public static function assigneeInactive(Builder $query): Builder
    {
        return $query->active()->where(fn (Builder $query) => $query->whereNull('assignee_id')
            ->orWhereNotIn('assignee_id', TenderQueues::staffUserIds()));
    }

    /**
     * Open / in-progress tasks past their due.
     *
     * @param  Builder<Task>  $query
     */
    public static function overdue(Builder $query): Builder
    {
        return $query->active()->where('due_at', '<', now());
    }

    /**
     * The tasks linked to $record, for a viewer who can open it (else nothing): open ones first (due ascending), then
     * the closed ones, newest first.
     *
     * @return array{open: int, overdue: bool, tasks: list<array{id: int, title: string, assignee: ?string, assignee_inactive: bool, due_at: Carbon, status: TaskStatus, overdue: bool, details: bool}>}
     */
    public static function forRecord(Model $record, User $viewer): array
    {
        if (! TaskRecords::canOpen($viewer, $record)) {
            return ['open' => 0, 'overdue' => false, 'tasks' => []];
        }

        $tasks = Task::query()
            ->with('assignee')
            ->where('taskable_type', $record->getMorphClass())
            ->where('taskable_id', (string) $record->getKey())
            ->get()
            ->sortBy([
                fn (Task $a, Task $b) => (int) ! $a->isActive() <=> (int) ! $b->isActive(),
                fn (Task $a, Task $b) => $a->isActive() ? $a->due_at <=> $b->due_at : $b->updated_at <=> $a->updated_at,
            ])
            ->values();

        $isAdmin = $viewer->hasRole('admin');

        return [
            'open' => $tasks->filter(fn (Task $task): bool => $task->isActive())->count(),
            'overdue' => $tasks->contains(fn (Task $task): bool => $task->isOverdue()),
            'tasks' => $tasks->map(fn (Task $task): array => [
                'id' => $task->id,
                'title' => $task->title,
                'assignee' => $task->assignee?->name,
                'assignee_inactive' => $task->assignee === null || ! $task->assignee->isStaff(),
                'due_at' => $task->due_at,
                'status' => $task->status,
                'overdue' => $task->isOverdue(),
                'details' => $isAdmin || $task->isParty($viewer),
            ])->all(),
        ];
    }
}
