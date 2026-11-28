{{--
    The Vazifalar section of a record page (S15 spec screen 13). panel: a document panel section right before Tarix
    (key crm-doc-section-tasks); card / courier: a card with its own heading (the company card's Overview tab, the
    courier delivery page). Rows for non-parties are plain (title, assignee, due, status; D23).
--}}
<div @if ($canAdd) x-on:crm-task-new.window="$wire.openCreate()" @endif data-record-tasks="{{ $hostType }}:{{ $hostId }}">
@if ($visible)
    @php($data = $this->data)
    @php($zone = (string) config('app.timezone'))
    @php($countBadge = $data['open'] > 0 ? '<span class="rounded-full px-2 py-px text-[11px] font-bold '.($data['overdue'] ? 'bg-warn-bg text-warn-fg' : 'bg-muted-bg text-muted-fg').'" data-tasks-open-badge>'.e(trans_choice('tasks_ui.count.badge', $data['open'], ['n' => $data['open']])).'</span>' : '')
    @if ($mode === 'panel')
        <x-crm.panel-section name="tasks" :title="__('tasks_ui.section.title')">
            <x-slot:badge>{!! $countBadge !!}</x-slot:badge>
            <div class="px-4 pb-4 sm:px-4.5" id="record-tasks">
                @include('livewire.crm.tasks.partials.record-task-list')
            </div>
        </x-crm.panel-section>
    @else
        <section id="record-tasks" class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="record-tasks-heading" data-record-tasks-card>
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
                <h2 id="record-tasks-heading" tabindex="-1" class="text-[15px] font-bold outline-none">{{ __('tasks_ui.section.title') }}</h2>
                {!! $countBadge !!}
                @if ($canAdd)
                    <button type="button" wire:click="openCreate" class="ml-auto inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[13px]" data-action="add-task">{{ __('tasks_ui.new') }}</button>
                @endif
            </div>
            <div class="px-4 py-3 sm:px-4.5">
                @include('livewire.crm.tasks.partials.record-task-list', ['hideAdd' => true])
            </div>
        </section>
    @endif

    @include('livewire.crm.tasks.partials.task-dialog')
    @include('livewire.crm.tasks.partials.task-sheet')
@endif
</div>
