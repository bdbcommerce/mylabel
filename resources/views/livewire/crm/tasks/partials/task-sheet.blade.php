{{--
    Task detail sheet (S15 spec screen 12, D17): a right sheet (role=dialog, focus trap) over the tasks list or the
    record page, URL ?task= (one history entry; Back closes it). Only the assignee, the author and an admin open it
    (else 404). Facts, description, result / cancel reason, the commands the viewer may run, history. Esc / ✕ close it
    and focus returns to the title link. Teleported to <body>.
--}}
@teleport('body')
<div>
@if ($sheet = $this->sheetTask)
    @php($zone = (string) config('app.timezone'))
    @php($due = \App\Livewire\Crm\Tasks\Index::dueDisplay($sheet))
    @php($label = \App\Livewire\Crm\Tasks\Index::recordView($sheet, auth()->user()))
    <div class="fixed inset-0 z-[60]" wire:key="task-sheet-{{ $sheet->id }}" data-task-sheet
         x-data="{ dialogOpen: !! document.querySelector('[data-task-dialog]'), close() { const id = @js((string) $sheet->id); $wire.closeSheet().then(() => [...document.querySelectorAll(`[data-task-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true })); } }"
         x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
         {{-- QA Major: the edit dialog reports opening / closing (crm-task-dialog), so the trap is reactive and focus comes back here on save and on discard. Esc stops at the sheet (never closes the document drawer behind it). --}}
         x-on:crm-task-dialog.window="dialogOpen = $event.detail.open; if (! $event.detail.open) { setTimeout(() => $refs.heading?.focus({ preventScroll: true }), 60); }"
         x-on:keydown.escape.stop="if (! $store.confirm.open && ! dialogOpen) { close() }">
        <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
        <aside role="dialog" aria-modal="true" aria-labelledby="task-sheet-title" x-trap.inert.noscroll="! $store.confirm.open && ! dialogOpen"
               class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[460px] sm:border-l sm:border-line">
            <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
                <div class="min-w-0 flex-1">
                    <p class="text-[12px] font-bold tracking-wide text-ink-soft uppercase">{{ __('tasks_ui.sheet.title') }}</p>
                    <h2 id="task-sheet-title" x-ref="heading" tabindex="-1" class="mt-0.5 text-base leading-snug font-bold break-words outline-none">{{ $sheet->title }}</h2>
                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                        <x-crm.badge :tone="$sheet->status->tone()">{{ $sheet->status->label() }}</x-crm.badge>
                        @if ($sheet->isActive() && ($sheet->assignee === null || ! $sheet->assignee->isStaff()))<x-crm.badge tone="warn">{{ __('tasks_ui.flags.assignee_inactive') }}</x-crm.badge>@endif
                    </div>
                </div>
                <button type="button" x-on:click="close()" class="-mr-1 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-9" aria-label="{{ __('tasks_ui.sheet.close') }}">
                    <x-crm.icon name="close" :size="18" />
                </button>
            </div>

            <div class="flex flex-col gap-4 px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                @if ($taskError)
                    <p class="rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-bad-fg" role="alert">{{ $taskError }}</p>
                @endif
                <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5" data-sheet-facts>
                    <dt class="text-ink-soft">{{ __('tasks_ui.fields.record') }}</dt>
                    <dd class="min-w-0">@include('livewire.crm.tasks.partials.record-label', ['label' => $label])</dd>
                    <dt class="text-ink-soft">{{ __('tasks_ui.fields.due') }}</dt>
                    <dd>
                        <b @class(['text-warn-fg' => $due['tone'] === 'warn', 'text-bad-fg' => $due['tone'] === 'bad'])>{{ $due['text'] }}</b>
                        <span class="block text-[12.5px] text-ink-soft">{{ $sheet->due_at->copy()->setTimezone($zone)->format('d.m.Y H:i') }} · {{ __('tenders_ui.fields.tashkent') }}@if ($due['tone'] === 'bad' && $due['sub']) · <span class="font-semibold text-bad-fg">{{ $due['sub'] }}</span>@endif</span>
                    </dd>
                    <dt class="text-ink-soft">{{ __('tasks_ui.fields.assignee') }}</dt>
                    <dd class="break-words">{{ $sheet->assignee?->name ?? '—' }}@if ($sheet->assignee)<span class="block text-[12.5px] text-ink-soft">{{ collect($sheet->assignee->getRoleNames())->map(fn ($role) => __("crm.roles.{$role}"))->implode(', ') }}</span>@endif</dd>
                    <dt class="text-ink-soft">{{ __('tasks_ui.fields.author') }}</dt>
                    <dd class="break-words">{{ $sheet->author?->name ?? '—' }}<span class="block text-[12.5px] text-ink-soft">{{ $sheet->created_at?->copy()->setTimezone($zone)->format('d.m.Y H:i') }}</span></dd>
                    @if (filled($sheet->description))
                        <dt class="text-ink-soft">{{ __('tasks_ui.fields.description') }}</dt>
                        <dd class="break-words whitespace-pre-line" data-sheet-description>{{ $sheet->description }}</dd>
                    @endif
                    @if ($sheet->status === \App\Enums\TaskStatus::Done)
                        <dt class="text-ink-soft">{{ __('tasks_ui.fields.result') }}</dt>
                        <dd class="break-words whitespace-pre-line">{{ $sheet->result_comment ?: '—' }}<span class="block text-[12.5px] text-ink-soft">{{ __('tasks_ui.sheet.completed', ['name' => $sheet->completer?->name ?? '—', 'date' => $sheet->completed_at?->copy()->setTimezone($zone)->format('d.m.Y H:i') ?? '—']) }}</span></dd>
                    @elseif ($sheet->status === \App\Enums\TaskStatus::Cancelled)
                        <dt class="text-ink-soft">{{ __('tasks_ui.fields.cancel_reason') }}</dt>
                        <dd class="break-words whitespace-pre-line">{{ $sheet->cancel_reason ?: '—' }}</dd>
                    @endif
                </dl>

                @include('livewire.crm.tasks.partials.task-actions', ['task' => $sheet, 'label' => $label, 'full' => true])

                <div>
                    <h3 class="mb-2 text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('tasks_ui.sheet.history') }}</h3>
                    <ol class="space-y-3" data-sheet-history>
                        @foreach ($sheet->statusHistory as $entry)
                            @php([$line, $detail] = \App\Livewire\Crm\Tasks\Index::historyLine($entry))
                            <li class="flex gap-3" wire:key="task-history-{{ $entry->id }}">
                                <span class="mt-1.5 size-2 flex-none rounded-full bg-slate-300"></span>
                                <div class="min-w-0">
                                    <p class="font-semibold break-words">{{ $line }}</p>
                                    @if ($detail)<p class="break-words whitespace-pre-line text-ink-soft">{{ $detail }}</p>@endif
                                    <p class="text-[12px] text-ink-soft">{{ $entry->user?->name ?? '—' }} · {{ $entry->created_at?->copy()->setTimezone($zone)->format('d.m.Y H:i') }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </div>
        </aside>
    </div>
@endif
</div>
@endteleport
