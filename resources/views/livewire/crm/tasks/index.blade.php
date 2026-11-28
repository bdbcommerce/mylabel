{{--
    Tasks list (S15 spec screen 10): chips (toggle buttons; one select on phones), search over the title and the linked
    record's number, cards below 56rem of list width (always for a courier), the table above. The title opens the
    detail sheet (?task=); quick Start / Done… and the ⋮ menu. "+ Vazifa" opens the dialog.
--}}
<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            @unless ($courier)<div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.overview') }}</div>@endunless
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.tasks') }}</h1>
        </div>
        @can('create', \App\Models\Task::class)
            <button type="button" wire:click="openCreate" class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:w-auto sm:min-h-10 sm:text-[13px]" data-action="new-task">
                {{ __('tasks_ui.new') }}
            </button>
        @endcan
    </div>

    @if ($taskNotice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-task-notice>{{ $taskNotice }}</div>
    @endif
    @if ($taskError && ! $this->sheetTask)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $taskError }}</div>
    @endif

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($chipLabel = fn (string $chip) => __("tasks_ui.chips.{$chip}").(isset($this->chipCounts[$chip]) && $this->chipCounts[$chip] > 0 ? ' · '.$this->chipCounts[$chip] : ''))
    @php($viewer = auth()->user())
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-60 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('tasks_ui.list.search') }}"
                           x-init="if (! window.matchMedia('(min-width: 640px)').matches) { $el.placeholder = @js(__('tasks_ui.list.search_short')) }"
                           aria-label="{{ __('tasks_ui.list.search') }}" aria-describedby="tasks-search-hint" data-tasks-search
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="tasks-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <label for="tasks-filter" class="sr-only">{{ __('tasks_ui.list.filter') }}</label>
            <select id="tasks-filter" x-data x-on:change="$wire.setFilter($event.target.value)"
                    @class(['min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary', 'sm:hidden' => ! $courier])>
                @foreach ($chips as $chip)
                    <option value="{{ $chip }}" @selected($filter === $chip) wire:key="task-chip-option-{{ $chip }}">{{ $chipLabel($chip) }}</option>
                @endforeach
            </select>

            @unless ($courier)
                <div class="hidden flex-wrap gap-2 sm:flex" role="group" aria-label="{{ __('tasks_ui.list.filter') }}">
                    @foreach ($chips as $chip)
                        <button type="button" wire:click="setFilter('{{ $chip }}')" wire:key="task-chip-{{ $chip }}" class="{{ $chipClass($filter === $chip) }}" aria-pressed="{{ $filter === $chip ? 'true' : 'false' }}" data-chip="{{ $chip }}">{{ $chipLabel($chip) }}</button>
                    @endforeach
                </div>
            @endunless
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,setFilter" wire:loading.attr="aria-busy">
        @if ($this->tasks->isEmpty())
            <div class="px-4 py-12 text-center" data-empty>
                @if ($searching)
                    <p class="font-semibold">{{ __('tasks_ui.list.empty_search', ['q' => \App\Services\Search\SearchTerm::clean($search)]) }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('tasks_ui.list.empty_hint') }}</p>
                @elseif ($filter === 'mine')
                    <p class="font-semibold">{{ __('tasks_ui.list.empty_mine') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('tasks_ui.list.empty_mine_hint') }}</p>
                    @can('create', \App\Models\Task::class)
                        <button type="button" wire:click="openCreate" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('tasks_ui.new') }}</button>
                    @endcan
                @else
                    <p class="font-semibold">{{ __('tasks_ui.list.empty', ['chip' => __("tasks_ui.chips.{$filter}")]) }}</p>
                @endif
            </div>
        @else
            @php($person = fn ($user) => $user === null ? '—' : ($user->id === $viewer->id ? '<span aria-hidden="true">'.e(__('tasks_ui.list.me')).'</span><span class="sr-only">'.e($user->name).'</span>' : e($user->name)))
            <ul @class(['divide-y divide-line', '@5xl:hidden' => ! $courier])>
                @foreach ($this->tasks as $task)
                    @php($due = \App\Livewire\Crm\Tasks\Index::dueDisplay($task))
                    @php($label = \App\Livewire\Crm\Tasks\Index::recordView($task, $viewer))
                    <li wire:key="task-card-{{ $task->id }}" class="flex flex-col gap-1.5 px-3 py-3.5 text-sm" data-task-card="{{ $task->id }}">
                        <div class="flex items-start gap-2">
                            <button type="button" wire:click="showTask({{ $task->id }})" class="min-h-11 min-w-0 flex-1 cursor-pointer text-left text-[15px] leading-snug font-semibold break-words text-primary-dark hover:underline sm:min-h-0" data-task-link="{{ $task->id }}">{{ $task->title }}</button>
                            <x-crm.badge :tone="$task->status->tone()">{{ $task->status->label() }}</x-crm.badge>
                        </div>
                        @if ($label)<div class="min-w-0">@include('livewire.crm.tasks.partials.record-label', ['label' => $label])</div>@endif
                        <div class="flex flex-wrap items-center gap-x-2 text-[13px]">
                            <b @class(['text-warn-fg' => $due['tone'] === 'warn', 'text-bad-fg' => $due['tone'] === 'bad'])>{{ $due['text'] }}@if ($due['tone'] === 'bad' && $due['sub']) · {{ $due['sub'] }}@endif</b>
                            <span class="text-ink-soft">
                                @if ((int) $task->assignee_id === $viewer->id && (int) $task->author_id !== $viewer->id)
                                    · {{ __('tasks_ui.list.from', ['name' => $task->author?->name ?? '—']) }}
                                @elseif ((int) $task->assignee_id !== $viewer->id)
                                    · {{ __('tasks_ui.list.assignee_line', ['name' => $task->assignee?->name ?? '—']) }}
                                @endif
                            </span>
                            @if ($task->isActive() && ($task->assignee === null || ! $task->assignee->isStaff()))<x-crm.badge tone="warn">{{ __('tasks_ui.flags.assignee_inactive') }}</x-crm.badge>@endif
                        </div>
                        @include('livewire.crm.tasks.partials.task-actions', ['task' => $task, 'label' => $label])
                    </li>
                @endforeach
            </ul>

            @unless ($courier)
                <div class="hidden @5xl:block">
                    <table class="w-full table-fixed border-collapse text-[13px]" data-tasks-table>
                        {{-- M2: fixed short columns; the author sits under the assignee; two quick buttons + ⋮ on one line. --}}
                        <colgroup><col class="w-10"><col><col><col class="w-40"><col class="w-32"><col class="w-32"><col class="w-[15.5rem]"></colgroup>
                        <thead>
                            <tr>
                                @foreach (['glyph', 'title', 'record', 'assignee', 'due', 'status', 'actions'] as $column)
                                    <th @class(['border-b border-line py-2.5', $column === 'glyph' ? 'px-2' : 'px-3', ' text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => $column === 'actions']) wire:key="task-col-{{ $column }}">
                                        @if (in_array($column, ['glyph', 'actions'], true))<span class="sr-only">{{ __("tasks_ui.list.columns.{$column}") }}</span>@else{{ __("tasks_ui.list.columns.{$column}") }}@endif
                                    </th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->tasks as $task)
                                @php($due = \App\Livewire\Crm\Tasks\Index::dueDisplay($task))
                                @php($label = \App\Livewire\Crm\Tasks\Index::recordView($task, $viewer))
                                <tr wire:key="task-{{ $task->id }}" class="border-b border-line align-top last:border-b-0" data-task-row="{{ $task->id }}">
                                    <td class="px-2 py-3">
                                        <span aria-hidden="true" @class(['flex size-4 items-center justify-center rounded border text-[10px] font-bold', 'border-line' => $task->status === \App\Enums\TaskStatus::Open, 'border-blue-400 bg-info-bg text-info-fg' => $task->status === \App\Enums\TaskStatus::InProgress, 'border-green-500 bg-ok-bg text-ok-fg' => $task->status === \App\Enums\TaskStatus::Done, 'border-red-300 bg-bad-bg text-bad-fg' => $task->status === \App\Enums\TaskStatus::Cancelled])>{{ match ($task->status) { \App\Enums\TaskStatus::InProgress => '▸', \App\Enums\TaskStatus::Done => '✓', \App\Enums\TaskStatus::Cancelled => '×', default => '' } }}</span>
                                    </td>
                                    <td class="px-3 py-3">
                                        <button type="button" wire:click="showTask({{ $task->id }})" class="cursor-pointer text-left font-semibold break-words text-primary-dark hover:underline" data-task-link="{{ $task->id }}">{{ $task->title }}</button>
                                        @if ($task->status === \App\Enums\TaskStatus::Done && filled($task->result_comment))
                                            <span class="mt-0.5 block line-clamp-2 text-xs break-words text-ink-soft">{{ __('tasks_ui.list.result', ['text' => $task->result_comment]) }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3">@include('livewire.crm.tasks.partials.record-label', ['label' => $label])</td>
                                    <td class="px-3 py-3 break-words">{!! $person($task->assignee) !!}@if ($task->isActive() && ($task->assignee === null || ! $task->assignee->isStaff()))<span class="mt-0.5 block"><x-crm.badge tone="warn">{{ __('tasks_ui.flags.assignee_inactive') }}</x-crm.badge></span>@endif
                                        @if ((int) $task->author_id !== (int) $task->assignee_id)<span class="mt-0.5 block text-xs text-ink-soft" data-task-author>{{ __('tasks_ui.list.from', ['name' => (int) $task->author_id === $viewer->id ? __('tasks_ui.list.me') : ($task->author?->name ?? '—')]) }}@if ($task->author && $task->author->hasRole('delivery')) · {{ __('crm.roles.delivery') }}@endif</span>@endif</td>
                                    <td class="px-3 py-3">
                                        <b @class(['tabular-nums', 'text-warn-fg' => $due['tone'] === 'warn', 'text-bad-fg' => $due['tone'] === 'bad', 'font-normal' => in_array($due['tone'], ['normal', 'muted'], true)])>{{ $due['text'] }}</b>
                                        @if ($due['tone'] === 'bad' && $due['sub'])<span class="block text-xs font-semibold text-bad-fg">{{ $due['sub'] }}</span>@endif
                                    </td>
                                    <td class="px-3 py-3"><x-crm.badge :tone="$task->status->tone()">{{ $task->status->label() }}</x-crm.badge>@if ($due['tone'] === 'muted' && $due['sub'])<span class="mt-0.5 block text-xs text-ink-soft">{{ $due['sub'] }}</span>@endif</td>
                                    <td class="px-3 py-3">@include('livewire.crm.tasks.partials.task-actions', ['task' => $task, 'label' => $label, 'nowrap' => true])</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endunless
        @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->tasks->firstItem() ?? 0, 'to' => $this->tasks->lastItem() ?? 0, 'total' => $this->tasks->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->tasks->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->tasks->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>

    @include('livewire.crm.tasks.partials.task-dialog')
    @include('livewire.crm.tasks.partials.task-sheet')
</div>
