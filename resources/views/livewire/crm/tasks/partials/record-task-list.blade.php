{{--
    The rows of a record's Vazifalar section (D23 / D33): open + in progress first (due ascending), then up to 3 newest
    closed ones and "Yopilganlarni koʻrsatish (N)". The title is a link to the detail sheet only for the assignee, the
    author and an admin ($task['details']); everyone else gets the plain title, assignee, due and status.
--}}
@php($hideAdd = $hideAdd ?? false)
@if ($taskNotice)
    <p class="mb-2 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2 text-[13px] text-ok-fg" role="status" data-task-notice>{{ $taskNotice }}</p>
@endif
@if ($taskError && ! $this->sheetTask)
    <p class="mb-2 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] text-bad-fg" role="alert">{{ $taskError }}</p>
@endif
@if ($openTasks === [] && $closedTasks === [] && $hiddenClosed === 0)
    <p class="py-1 text-[13px] text-ink-soft" data-record-tasks-empty>{{ __('tasks_ui.section.empty') }}</p>
@else
    <ul class="divide-y divide-line" data-record-task-list>
        @foreach ([...$openTasks, ...$closedTasks] as $row)
            @php($status = $row['status'])
            @php($task = new \App\Models\Task(['due_at' => $row['due_at'], 'status' => $status]))
            @php($due = \App\Livewire\Crm\Tasks\RecordTasks::dueDisplay($task))
            <li class="flex items-start gap-2.5 py-2.5 text-sm sm:text-[13px]" wire:key="record-task-{{ $row['id'] }}" data-record-task="{{ $row['id'] }}">
                <span aria-hidden="true" @class(['mt-0.5 flex size-4 flex-none items-center justify-center rounded border text-[10px] font-bold', 'border-line' => $status === \App\Enums\TaskStatus::Open, 'border-blue-400 bg-info-bg text-info-fg' => $status === \App\Enums\TaskStatus::InProgress, 'border-green-500 bg-ok-bg text-ok-fg' => $status === \App\Enums\TaskStatus::Done, 'border-red-300 bg-bad-bg text-bad-fg' => $status === \App\Enums\TaskStatus::Cancelled])>{{ match ($status) { \App\Enums\TaskStatus::InProgress => '▸', \App\Enums\TaskStatus::Done => '✓', \App\Enums\TaskStatus::Cancelled => '×', default => '' } }}</span>
                <div class="min-w-0 flex-1">
                    @if ($row['details'])
                        <button type="button" wire:click="showTask({{ $row['id'] }})" class="min-h-11 cursor-pointer text-left font-semibold break-words text-primary-dark hover:underline sm:min-h-0" data-task-link="{{ $row['id'] }}">{{ $row['title'] }}</button>
                    @else
                        <b class="font-semibold break-words" data-task-plain>{{ $row['title'] }}</b>
                    @endif
                    <span class="block text-[12.5px] text-ink-soft">{{ $row['assignee'] ?? '—' }} · {{ $status->label() }}@if ($row['assignee_inactive'] && in_array($status, [\App\Enums\TaskStatus::Open, \App\Enums\TaskStatus::InProgress], true)) · <span class="font-semibold text-warn-fg">{{ __('tasks_ui.flags.assignee_inactive') }}</span>@endif</span>
                </div>
                <span @class(['flex-none text-right text-[12.5px] leading-tight tabular-nums', 'font-semibold text-warn-fg' => $due['tone'] === 'warn', 'font-semibold text-bad-fg' => $due['tone'] === 'bad', 'text-ink-soft' => in_array($due['tone'], ['normal', 'muted'], true)])>
                    {{ $due['text'] }}@if ($due['tone'] === 'bad' && $due['sub'])<span class="block">{{ $due['sub'] }}</span>@endif
                </span>
            </li>
        @endforeach
    </ul>
@endif
<div class="mt-2 flex flex-wrap items-center gap-2">
    @if ($canAdd && ! $hideAdd)
        <button type="button" wire:click="openCreate" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[13px]" data-action="add-task">{{ __('tasks_ui.new') }}</button>
    @endif
    @if ($hiddenClosed > 0)
        <button type="button" wire:click="$set('showAllClosed', true)" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-2 text-[13px] font-semibold text-primary hover:bg-muted-bg sm:min-h-8" data-action="show-closed">{{ __('tasks_ui.section.show_closed', ['n' => $hiddenClosed]) }}</button>
    @elseif ($showAllClosed && count($closedTasks) > 3)
        <button type="button" wire:click="$set('showAllClosed', false)" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-2 text-[13px] font-semibold text-primary hover:bg-muted-bg sm:min-h-8">{{ __('tasks_ui.section.hide_closed') }}</button>
    @endif
</div>
