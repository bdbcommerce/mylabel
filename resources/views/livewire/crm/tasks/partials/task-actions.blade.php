{{--
    A task's quick commands (spec screen 10 notes): Boshlash (assignee, open; no dialog) · Bajarildi… · ⋮ = Ochish ·
    Tahrirlash… · Qayta tayinlash… · Bekor qilish… · Qayta ochish… · Yozuvni ochish. Only what the viewer may run is
    rendered. $task, $label (TaskRecords::label for the viewer), $full (the sheet: buttons instead of the menu).
--}}
@php($full = $full ?? false)
@php($G = \Illuminate\Support\Facades\Gate::class)
@php($TD = \App\Livewire\Crm\Tasks\TaskDialogs::class)
@php($btn = 'inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold whitespace-nowrap hover:bg-muted-bg sm:min-h-8 sm:text-[13px]')
@php($canStart = $G::allows('start', $task))
@php($canDone = $G::allows('complete', $task))
@php($canEdit = $G::allows('update', $task))
@php($canCancel = $G::allows('cancel', $task))
@php($canReopen = $G::allows('reopen', $task))
@if ($full)
    <div class="flex flex-wrap gap-2" data-sheet-actions>
        @if ($canStart)<button type="button" class="{{ $btn }}" wire:click="startTask({{ $task->id }})" data-action="start-task">{{ __('tasks_ui.commands.start') }}</button>@endif
        @if ($canDone)<button type="button" class="{{ $btn }} border-primary bg-primary text-white hover:bg-primary-dark" x-on:click="{{ $TD::done($task) }}" data-action="done-task">{{ __('tasks_ui.commands.done') }}</button>@endif
        @if ($canEdit)<button type="button" class="{{ $btn }}" wire:click="openEdit({{ $task->id }})" data-action="edit-task">{{ __('tasks_ui.commands.edit') }}</button>@endif
        @if ($canEdit)<button type="button" class="{{ $btn }}" x-on:click="{{ $TD::reassign($task) }}" data-action="reassign-task">{{ __('tasks_ui.commands.reassign') }}</button>@endif
        @if ($canCancel)<button type="button" class="{{ $btn }} border-red-200 text-red-600 hover:bg-bad-bg" x-on:click="{{ $TD::cancel($task) }}" data-action="cancel-task">{{ __('tasks_ui.commands.cancel') }}</button>@endif
        @if ($canReopen)<button type="button" class="{{ $btn }}" x-on:click="{{ $TD::reopen($task) }}" data-action="reopen-task">{{ __('tasks_ui.commands.reopen') }}</button>@endif
    </div>
@else
    <div @class(['flex items-center justify-end gap-1.5', ($nowrap ?? false) ? 'flex-nowrap' : 'flex-wrap']) data-task-actions="{{ $task->id }}">
        @if ($canStart)<button type="button" class="{{ $btn }}" wire:click="startTask({{ $task->id }})" data-action="start-task">{{ __('tasks_ui.commands.start') }}</button>@endif
        @if ($canDone)<button type="button" class="{{ $btn }}" x-on:click="{{ $TD::done($task) }}" data-action="done-task">{{ __('tasks_ui.commands.done') }}</button>@endif
        @if ($task->isActive() && ! $canDone && $G::allows('reassign', $task) && ($task->assignee === null || ! $task->assignee->isStaff()))
            <button type="button" class="{{ $btn }}" x-on:click="{{ $TD::reassign($task) }}" data-action="reassign-task">{{ __('tasks_ui.commands.reassign') }}</button>
        @endif
        <x-crm.row-menu :label="__('tasks_ui.commands.actions', ['title' => $task->title])">
            <x-crm.row-menu-item wire:click="showTask({{ $task->id }})">{{ __('tasks_ui.commands.open') }}</x-crm.row-menu-item>
            @if ($canEdit)
                <x-crm.row-menu-item wire:click="openEdit({{ $task->id }})">{{ __('tasks_ui.commands.edit') }}</x-crm.row-menu-item>
                <x-crm.row-menu-item x-on:click="{{ $TD::reassign($task) }}">{{ __('tasks_ui.commands.reassign') }}</x-crm.row-menu-item>
            @endif
            @if ($canCancel)<x-crm.row-menu-item danger x-on:click="{{ $TD::cancel($task) }}">{{ __('tasks_ui.commands.cancel') }}</x-crm.row-menu-item>@endif
            @if ($canReopen)<x-crm.row-menu-item x-on:click="{{ $TD::reopen($task) }}">{{ __('tasks_ui.commands.reopen') }}</x-crm.row-menu-item>@endif
            @if (($label['url'] ?? null) !== null)
                <x-crm.row-menu-item x-on:click="window.location.assign({{ \Illuminate\Support\Js::from($label['url']) }})">{{ __('tasks_ui.commands.open_record') }}</x-crm.row-menu-item>
            @endif
        </x-crm.row-menu>
    </div>
@endif
