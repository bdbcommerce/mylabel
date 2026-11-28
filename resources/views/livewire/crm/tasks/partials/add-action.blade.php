{{-- "+ Vazifa" in a record page's commands (S15 spec screen 13): opens the Vazifalar section's dialog (crm-task-new). --}}
@can('create', \App\Models\Task::class)
    <x-crm.panel-action icon="tasks" :label="__('tasks_ui.new')" x-on:click="$dispatch('crm-task-new')" data-add-task />
@endcan
