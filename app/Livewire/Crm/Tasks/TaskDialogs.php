<?php

namespace App\Livewire\Crm\Tasks;

use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Js;

/**
 * The x-crm.confirm-modal calls of the task commands (S15 spec screen 11, "Done / cancel / reopen"): Done (optional
 * result, sent to the author), Cancel (reason), Reopen (reason; a new due when the old one has passed, user Q-C),
 * Reassign (staff select). Re-checked by TaskWorkflow.
 */
class TaskDialogs
{
    /**
     * @param  array<string, mixed>  $config
     */
    private static function ask(array $config, string $action): string
    {
        return '$store.confirm.ask(Object.assign('.Js::from($config + ['busy' => __('tasks_ui.dialog.saving')]).', { action: (input) => '.$action.' }))';
    }

    public static function done(Task $task): string
    {
        return self::ask([
            'title' => __('tasks_ui.dialog.done_title'),
            'body' => $task->title,
            'confirm' => __('tasks_ui.dialog.done_confirm'),
            'reason' => 'optional',
            'reasonLabel' => __('tasks_ui.fields.result'),
            'note' => $task->author_id !== null && (int) $task->author_id !== (int) $task->assignee_id ? __('tasks_ui.dialog.done_result_hint') : null,
        ], '$wire.completeTask('.$task->id.', input.reason)');
    }

    public static function cancel(Task $task): string
    {
        return self::ask([
            'title' => __('tasks_ui.dialog.cancel_title'),
            'body' => __('tasks_ui.dialog.cancel_body', ['title' => $task->title, 'name' => $task->assignee?->name ?? '—']),
            'confirm' => __('tasks_ui.dialog.cancel_confirm'),
            'cancel' => __('tasks_ui.dialog.cancel_back'),
            'tone' => 'danger',
            'reason' => 'required',
            'reasonLabel' => __('tasks_ui.fields.reason'),
        ], '$wire.cancelTask('.$task->id.', input.reason)');
    }

    public static function reopen(Task $task): string
    {
        $needsDue = TaskWorkflow::reopenNeedsNewDue($task);
        $closedAt = ($task->completed_at ?? $task->updated_at)?->copy()->setTimezone((string) config('app.timezone'));

        return self::ask([
            'title' => __('tasks_ui.dialog.reopen_title'),
            'body' => __('tasks_ui.dialog.reopen_body', ['title' => $task->title, 'status' => $task->status->label(), 'date' => $closedAt?->format('d.m H:i') ?? '—']),
            'confirm' => __('tasks_ui.dialog.reopen_confirm'),
            'reason' => 'required',
            'reasonLabel' => __('tasks_ui.fields.reason'),
            'inputs' => $needsDue ? [
                ['name' => 'date', 'label' => __('tasks_ui.dialog.reopen_due'), 'type' => 'date', 'required' => true, 'value' => now()->setTimezone((string) config('app.timezone'))->addDay()->format('Y-m-d'),
                    'hint' => __('tasks_ui.dialog.reopen_due_hint', ['time' => (string) config('crm.tasks.default_time', '18:00')])],
                ['name' => 'time', 'label' => __('tasks_ui.dialog.reopen_time'), 'type' => 'time'],
            ] : [],
        ], '$wire.reopenTask('.$task->id.', input.reason, input.inputs)');
    }

    public static function reassign(Task $task): string
    {
        $options = User::query()->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', (array) config('crm.staff_roles', [])))
            ->whereKeyNot((int) $task->assignee_id)->with('roles:id,name')->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $user): array => ['value' => (string) $user->id, 'label' => $user->name.' · '.collect($user->getRoleNames())->map(fn ($role) => __("crm.roles.{$role}"))->implode(', ')])
            ->values()->all();

        return self::ask([
            'title' => __('tasks_ui.dialog.reassign_title'),
            'body' => $task->title,
            'confirm' => __('tasks_ui.dialog.reassign_confirm'),
            'selects' => [[
                'name' => 'assignee', 'label' => __('tasks_ui.fields.assignee'), 'value' => '', 'required' => true, 'requiredError' => __('tasks_ui.dialog.reassign_required'),
                'options' => [['value' => '', 'label' => __('tasks_ui.dialog.reassign_pick')], ...$options],
            ]],
        ], '$wire.reassignTask('.$task->id.', input.selects.assignee ?? \'\')');
    }
}
