<?php

namespace App\Policies;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Tasks (S15 T1/T2, review §3.3, spec §1). Every staff role has tasks.view / .manage; Task::visibleTo() decides which
 * records (assignee or author, admin all), out of scope = 404. Start: the assignee only. Done: assignee, author, admin.
 * Cancel, edit, reassign: author or admin, while open / in progress. Reopen: author, assignee, admin. TaskWorkflow
 * re-checks under a row lock.
 */
class TaskPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('tasks.view');
    }

    public function view(User $user, Task $task): Response
    {
        return $task->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->can('tasks.manage') && $user->isStaff();
    }

    public function start(User $user, Task $task): Response
    {
        return $this->guard($user, $task, (int) $task->assignee_id === $user->id, [TaskStatus::Open]);
    }

    public function complete(User $user, Task $task): Response
    {
        return $this->guard($user, $task, $task->isParty($user) || $user->hasRole('admin'), [TaskStatus::Open, TaskStatus::InProgress]);
    }

    public function cancel(User $user, Task $task): Response
    {
        return $this->guard($user, $task, $this->isAuthorOrAdmin($user, $task), [TaskStatus::Open, TaskStatus::InProgress]);
    }

    /**
     * Title, description, due, assignee (and the linked record) while open or in progress.
     */
    public function update(User $user, Task $task): Response
    {
        return $this->guard($user, $task, $this->isAuthorOrAdmin($user, $task), [TaskStatus::Open, TaskStatus::InProgress]);
    }

    public function reassign(User $user, Task $task): Response
    {
        return $this->update($user, $task);
    }

    public function reopen(User $user, Task $task): Response
    {
        return $this->guard($user, $task, $task->isParty($user) || $user->hasRole('admin'), [TaskStatus::Done, TaskStatus::Cancelled]);
    }

    private function isAuthorOrAdmin(User $user, Task $task): bool
    {
        return (int) $task->author_id === $user->id || $user->hasRole('admin');
    }

    /**
     * @param  list<TaskStatus>  $statuses
     */
    private function guard(User $user, Task $task, bool $allowedPerson, array $statuses): Response
    {
        if (! $task->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('tasks.manage') || ! $allowedPerson) {
            return Response::deny();
        }

        return in_array($task->status, $statuses, true)
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $task->status->label()]));
    }
}
