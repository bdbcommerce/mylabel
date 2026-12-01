{{--
    Task create / edit dialog (S15 spec screen 11, D18): a modal, a bottom sheet below 640px. Fields: title, description
    (parties only, never sent to Telegram), due date (Bugun / Ertaga / Dushanba helpers, D19) + optional time (empty =
    18:00 Tashkent), assignee ("Oʻzim" first, role shown, a filter from 15 people, "no Telegram" hint, D20), linked
    record (chip, or a type filter + combobox: 3 characters, ≤ 5 per type, the viewer's own scope; a courier only their
    deliveries) and the "X can't open this record" warning (never blocks). Esc / ✕ / Cancel on a dirty form asks first.
    Teleported to <body> (the document panel may be inert / transformed).
--}}
@teleport('body')
<div>
@if ($this->taskDialog)
    @php($fieldIds = ['taskTitle' => 'task-title', 'dueDate' => 'task-due', 'dueTime' => 'task-time', 'assigneeId' => 'task-assignee', 'recordId' => 'task-record-search'])
    @php($taskErrors = collect(array_keys($fieldIds))->filter(fn ($field) => $errors->has($field))->values())
    @php($input = 'min-h-11 w-full rounded-lg border border-line bg-canvas px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
    @php($label = 'mb-1 block text-sm font-semibold sm:text-[13px]')
    @php($hint = 'mt-1 text-[12.5px] text-ink-soft')
    @php($error = 'mt-1 text-[12.5px] font-semibold text-bad-fg')
    @php($chipBtn = fn (bool $on) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-8'.($on ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($assignee = collect($this->assigneeOptions)->firstWhere('id', (int) $assigneeId))
    <div class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center sm:p-4" data-task-dialog
         x-data="{
             typed: false,
             init() { window.dispatchEvent(new CustomEvent('crm-task-dialog', { detail: { open: true } })); },
             destroy() { window.dispatchEvent(new CustomEvent('crm-task-dialog', { detail: { open: false } })); },
             close() {
                 if (! this.typed && this.$root.dataset.dirty !== 'true') { $wire.closeTaskDialog(); return; }
                 $store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('tasks_ui.dialog.discard_title')) }}, body: {{ \Illuminate\Support\Js::from(__('tasks_ui.dialog.discard_body')) }},
                     confirm: {{ \Illuminate\Support\Js::from(__('tasks_ui.dialog.discard_confirm')) }}, cancel: {{ \Illuminate\Support\Js::from(__('tasks_ui.dialog.keep')) }}, tone: 'danger',
                     action: () => { $wire.closeTaskDialog(); } });
             },
         }"
         x-init="$nextTick(() => document.getElementById({{ \Illuminate\Support\Js::from($taskErrors->isNotEmpty() ? 'task-errors' : 'task-title') }})?.focus())"
         x-on:input="if (! $event.target.closest('[data-guard-ignore]')) { typed = true; }" data-dirty="{{ $this->isTaskDirty() ? 'true' : 'false' }}"
         x-on:keydown.escape.stop.prevent="if (! $store.confirm.open) { close(); }">
        <div class="absolute inset-0 bg-ink/45" x-on:click="close()" aria-hidden="true"></div>
        <form wire:submit="saveTask" class="relative flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl bg-white shadow-2xl sm:max-w-[580px] sm:rounded-2xl"
              role="dialog" aria-modal="true" aria-labelledby="task-dialog-title" x-trap.inert.noscroll="! $store.confirm.open" novalidate>
            <div class="flex items-start gap-2 border-b border-line px-5 pt-4 pb-3">
                <h2 id="task-dialog-title" class="min-w-0 flex-1 pt-1.5 text-[17px] leading-snug font-bold">{{ $editingTaskId === null ? __('tasks_ui.dialog.title_new') : __('tasks_ui.dialog.title_edit') }}</h2>
                <button type="button" x-on:click="close()" class="-mr-2 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-9" aria-label="{{ __('crm.confirm.close') }}">
                    <x-crm.icon name="close" :size="18" />
                </button>
            </div>

            <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4 text-sm sm:text-[13.5px]">
                @if ($taskErrors->isNotEmpty())
                    <div id="task-errors" tabindex="-1" role="alert" class="rounded-[11px] border border-red-200 bg-bad-bg px-3.5 py-2.5 text-bad-fg outline-none" data-task-errors>
                        <p class="font-semibold">{{ trans_choice('tasks_ui.dialog.error_summary', $taskErrors->count(), ['n' => $taskErrors->count()]) }}</p>
                        <ul class="mt-1 list-disc pl-5">
                            @foreach ($taskErrors as $field)
                                <li><a href="#{{ $fieldIds[$field] }}" class="inline-flex min-h-11 items-center underline sm:min-h-0" x-on:click.prevent="document.getElementById({{ \Illuminate\Support\Js::from($fieldIds[$field]) }})?.focus()">{{ $errors->first($field) }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div>
                    <label for="task-title" class="{{ $label }}">{{ __('tasks_ui.fields.title') }} <span class="text-bad-fg" aria-hidden="true">*</span></label>
                    <input id="task-title" type="text" wire:model="taskTitle" maxlength="255" class="{{ $input }}" aria-required="true"
                           @error('taskTitle') aria-invalid="true" aria-describedby="task-title-error" @enderror>
                    @error('taskTitle')<p id="task-title-error" class="{{ $error }}">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="task-description" class="{{ $label }}">{{ __('tasks_ui.fields.description') }}</label>
                    <textarea id="task-description" rows="3" wire:model="taskDescription" maxlength="5000" placeholder="{{ __('tasks_ui.dialog.description_placeholder') }}" aria-describedby="task-description-hint"
                              class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]"></textarea>
                    <p id="task-description-hint" class="{{ $hint }}">{{ __('tasks_ui.dialog.description_hint') }}</p>
                </div>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="task-due" class="{{ $label }}">{{ __('tasks_ui.fields.due') }} <span class="text-bad-fg" aria-hidden="true">*</span></label>
                        <input id="task-due" type="date" wire:model="dueDate" class="{{ $input }}" aria-required="true"
                               @error('dueDate') aria-invalid="true" aria-describedby="task-due-error" @enderror>
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            @foreach (['today', 'tomorrow', 'monday'] as $quick)
                                <button type="button" wire:click="quickDue('{{ $quick }}')" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-8 sm:text-[12.5px]" data-due-quick="{{ $quick }}">{{ __('tasks_ui.dialog.'.$quick) }}</button>
                            @endforeach
                        </div>
                        @error('dueDate')<p id="task-due-error" class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="task-time" class="{{ $label }}">{{ __('tasks_ui.fields.time') }}</label>
                        <input id="task-time" type="time" wire:model="dueTime" class="{{ $input }}" placeholder="{{ config('crm.tasks.default_time', '18:00') }}" aria-describedby="task-time-hint @error('dueTime') task-time-error @enderror"
                               @error('dueTime') aria-invalid="true" @enderror>
                        <p id="task-time-hint" class="{{ $hint }}">{{ __('tasks_ui.dialog.time_hint', ['time' => config('crm.tasks.default_time', '18:00')]) }}</p>
                        @error('dueTime')<p id="task-time-error" class="{{ $error }}">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div>
                    <label for="task-assignee" class="{{ $label }}">{{ __('tasks_ui.fields.assignee') }} <span class="text-bad-fg" aria-hidden="true">*</span></label>
                    @if ($this->showsAssigneeSearch())
                        <input type="search" wire:model.live.debounce.250ms="assigneeSearch" placeholder="{{ __('tasks_ui.dialog.assignee_search') }}" aria-label="{{ __('tasks_ui.dialog.assignee_search') }}" aria-controls="task-assignee" class="{{ $input }} mb-2" data-assignee-search data-guard-ignore>
                    @endif
                    <select id="task-assignee" wire:model.live="assigneeId" class="{{ $input }} cursor-pointer bg-white" aria-required="true" aria-describedby="task-assignee-hint @error('assigneeId') task-assignee-error @enderror"
                            @error('assigneeId') aria-invalid="true" @enderror>
                        @foreach ($this->assigneeOptions as $option)
                            <option value="{{ $option['id'] }}" wire:key="assignee-{{ $option['id'] }}">{{ $option['label'] }}</option>
                        @endforeach
                    </select>
                    <p id="task-assignee-hint" class="{{ $hint }}">
                        @if ($assignee && ! $assignee['telegram'] && $assignee['id'] !== auth()->id())
                            {{ __('tasks_ui.dialog.no_telegram', ['name' => $assignee['name']]) }}
                        @elseif ($this->creatorOption() !== null)
                            {{ __('tasks_ui.dialog.creator_hint') }}
                        @else
                            {{ __('tasks_ui.dialog.assignee_hint') }}
                        @endif
                    </p>
                    @error('assigneeId')<p id="task-assignee-error" class="{{ $error }}">{{ $message }}</p>@enderror
                </div>

                <div>
                    <span class="{{ $label }}" id="task-record-label">{{ __('tasks_ui.fields.record') }}</span>
                    @if ($picked = $this->pickedRecord)
                        <div class="flex items-start gap-2 rounded-[11px] border border-line bg-canvas px-3 py-2.5" data-picked-record>
                            <div class="min-w-0 flex-1">@include('livewire.crm.tasks.partials.record-label', ['label' => $picked + ['client' => null]])</div>
                            <button type="button" wire:click="clearRecord" class="-my-1 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-8" aria-label="{{ __('tasks_ui.dialog.record_remove') }}"><x-crm.icon name="close" :size="15" /></button>
                        </div>
                    @else
                        @php($types = $this->linkableTypes())
                        @if (count($types) > 1)
                            <div class="mb-2 flex flex-wrap gap-1.5" role="group" aria-label="{{ __('tasks_ui.dialog.record_types') }}">
                                <button type="button" wire:click="setRecordFilter('all')" class="{{ $chipBtn($recordFilter === 'all') }}" aria-pressed="{{ $recordFilter === 'all' ? 'true' : 'false' }}">{{ __('tasks_ui.dialog.record_all') }}</button>
                                @foreach ($types as $type)
                                    <button type="button" wire:click="setRecordFilter('{{ $type }}')" class="{{ $chipBtn($recordFilter === $type) }}" aria-pressed="{{ $recordFilter === $type ? 'true' : 'false' }}" wire:key="record-type-{{ $type }}">{{ __('tasks.record_types.'.$type) }}</button>
                                @endforeach
                            </div>
                        @endif
                        @php($results = $this->recordResults)
                        @php($count = collect($results)->sum(fn ($group) => count($group['rows'])))
                        <div x-data="{ active: -1, options() { return [...$el.querySelectorAll('[role=option]:not([aria-disabled=true])')]; },
                                       move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: 'nearest' }); },
                                       pick() { const o = this.options(); if (this.active >= 0 && o[this.active]) { o[this.active].click(); return true; } return false; } }">
                            <input id="task-record-search" data-guard-ignore type="search" role="combobox" autocomplete="off" wire:model.live.debounce.300ms="recordSearch"
                                   aria-labelledby="task-record-label" aria-autocomplete="list" @if (\App\Services\Search\SearchTerm::isLongEnough($recordSearch)) aria-controls="task-record-results" @endif
                                   aria-expanded="{{ $results !== [] ? 'true' : 'false' }}" x-bind:aria-activedescendant="active >= 0 ? 'task-record-option-' + active : null"
                                   aria-describedby="task-record-hint @error('recordId') task-record-error @enderror" placeholder="{{ __('tasks_ui.dialog.record_search') }}"
                                   x-on:input="active = -1; document.getElementById('task-record-results')?.setAttribute('data-stale', '')"
                                   x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                                   x-on:keydown.enter="if (pick()) { $event.preventDefault(); }"
                                   x-on:keydown.escape="if ($el.value !== '') { $event.stopPropagation(); $wire.set('recordSearch', ''); }"
                                   @error('recordId') aria-invalid="true" @enderror
                                   class="{{ $input }}">
                            <p id="task-record-hint" class="{{ $hint }}">{{ $this->isCourier() ? __('tasks_ui.dialog.record_hint_courier') : __('tasks_ui.dialog.record_hint') }}</p>
                            <p class="sr-only" role="status" aria-live="polite">{{ \App\Services\Search\SearchTerm::isLongEnough($recordSearch) ? ($count > 0 ? __('tasks_ui.dialog.record_found', ['n' => $count]) : __('tasks_ui.dialog.record_nothing')) : '' }}</p>
                            @error('recordId')<p id="task-record-error" class="{{ $error }}">{{ $message }}</p>@enderror
                            @if (\App\Services\Search\SearchTerm::isLongEnough($recordSearch))
                                <div id="task-record-results" role="listbox" aria-labelledby="task-record-label" wire:loading.attr="data-stale" wire:target="recordSearch,setRecordFilter"
                                     class="mt-2 max-h-64 overflow-y-auto rounded-[11px] border border-line transition-opacity data-stale:pointer-events-none data-stale:opacity-40" data-record-results>
                                    @php($optionIndex = 0)
                                    @forelse ($results as $group)
                                        <div role="group" aria-label="{{ $group['label'] }}" wire:key="record-group-{{ $group['type'] }}">
                                            <div class="bg-canvas px-3 py-1.5 text-[11px] font-bold tracking-wider text-ink-soft uppercase" aria-hidden="true">{{ $group['label'] }}</div>
                                            @foreach ($group['rows'] as $row)
                                                <div id="task-record-option-{{ $optionIndex }}" role="option" aria-selected="false" x-bind:aria-selected="(active === {{ $optionIndex }}).toString()" wire:key="record-option-{{ $group['type'] }}-{{ $row['id'] }}"
                                                     x-bind:class="active === {{ $optionIndex }} && 'bg-muted-bg'"
                                                     wire:click="pickRecord('{{ $group['type'] }}', '{{ $row['id'] }}')"
                                                     class="flex min-h-11 cursor-pointer items-center gap-2 border-t border-line px-3 py-2 hover:bg-muted-bg" data-record-option="{{ $group['type'] }}:{{ $row['id'] }}">
                                                    <span class="min-w-0 flex-1">
                                                        <span class="block font-semibold [overflow-wrap:anywhere]">{{ $row['title'] }}</span>
                                                        @if ($row['meta'])<span class="block text-[12px] text-ink-soft">{{ $row['meta'] }}</span>@endif
                                                    </span>
                                                    @if ($row['status'])<x-crm.badge :tone="$row['tone'] ?? 'muted'">{{ $row['status'] }}</x-crm.badge>@endif
                                                </div>
                                                @php($optionIndex++)
                                            @endforeach
                                        </div>
                                    @empty
                                        <p class="px-3 py-3 text-ink-soft">{{ __('tasks_ui.dialog.record_nothing') }}</p>
                                    @endforelse
                                </div>
                            @endif
                        </div>
                    @endif
                    @if ($warning = $this->cantOpenWarning)
                        <p class="mt-2 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-warn-fg" role="status" data-cant-open>{{ $warning }}</p>
                    @endif
                </div>
            </div>

            <div class="grid grid-cols-1 gap-2 border-t border-line px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:flex sm:justify-end">
                <button type="button" x-on:click="close()" class="order-2 min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:order-1 sm:min-h-10 sm:text-[13px]">{{ __('tasks_ui.dialog.cancel') }}</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="saveTask" data-action="save-task"
                        class="order-1 min-h-11 cursor-pointer rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:order-2 sm:min-h-10 sm:text-[13px]">
                    <span wire:loading.remove wire:target="saveTask">{{ __('tasks_ui.dialog.save') }}</span><span wire:loading wire:target="saveTask">{{ __('tasks_ui.dialog.saving') }}</span>
                </button>
            </div>
        </form>
    </div>
@endif
</div>
@endteleport
