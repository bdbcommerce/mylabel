{{--
    "N ochiq vazifa" in a record's bar (S15 D21): shown only with ≥ 1 open task, amber "· muddati oʻtgan" when any is
    overdue. Tasks\RecordTasks updates it in place (window event crm-tasks-count { key, open, overdue, label, sr }).
    Activating it opens the document panel and moves focus to the Vazifalar section heading (mode=panel), switches the
    company card to its Overview tab (mode=card), or scrolls to the section on the page (mode=scroll).
--}}
@props(['record', 'mode' => 'panel'])

@php($counts = \App\Services\Tasks\TaskQueues::forRecord($record, auth()->user()))
@php($labels = \App\Livewire\Crm\Tasks\RecordTasks::countLabels($counts['open'], $counts['overdue']))
@php($key = $record->getMorphClass().':'.$record->getKey())
<button type="button" data-tasks-count="{{ $key }}"
        x-data="{
            open: {{ (int) $counts['open'] }},
            overdue: {{ $counts['overdue'] ? 'true' : 'false' }},
            label: {{ \Illuminate\Support\Js::from($labels['label']) }},
            sr: {{ \Illuminate\Support\Js::from($labels['sr']) }},
            go() {
                const mode = {{ \Illuminate\Support\Js::from($mode) }};
                const focusSection = () => setTimeout(() => (document.querySelector('section.doc-section h2 button[aria-controls=doc-section-tasks]') ?? document.getElementById('record-tasks-heading'))?.focus(), 120);
                if (mode === 'panel') {
                    const page = document.querySelector('.doc-page');
                    if (page) { Alpine.$data(page).openPanel(); }
                    window.dispatchEvent(new CustomEvent('crm-open-section', { detail: { name: 'tasks' } }));
                    focusSection();
                } else if (mode === 'card') {
                    $wire.setTab('overview').then(() => setTimeout(() => { const heading = document.getElementById('record-tasks-heading'); heading?.scrollIntoView({ block: 'center' }); heading?.focus({ preventScroll: true }); }, 80));
                } else {
                    const heading = document.getElementById('record-tasks-heading');
                    heading?.scrollIntoView({ block: 'center' });
                    heading?.focus({ preventScroll: true });
                }
            },
        }"
        x-on:crm-tasks-count.window="if ($event.detail.key === {{ \Illuminate\Support\Js::from($key) }}) { open = $event.detail.open; overdue = $event.detail.overdue; label = $event.detail.label; sr = $event.detail.sr; }"
        x-show="open > 0" @if ($counts['open'] === 0) style="display: none" @endif
        x-on:click="go()" aria-controls="{{ $mode === 'panel' ? 'doc-section-tasks' : 'record-tasks' }}"
        {{-- One source of truth for the colour (review m1): data-overdue, set by the server and kept by Alpine. --}}
        data-overdue="{{ $counts['overdue'] ? 'true' : 'false' }}" x-bind:data-overdue="overdue.toString()"
        {{ $attributes->class('inline-flex min-h-11 flex-none cursor-pointer items-center gap-1.5 rounded-full border border-line bg-white px-3 text-[13px] font-semibold text-ink hover:brightness-95 data-[overdue=true]:border-amber-300 data-[overdue=true]:bg-warn-bg data-[overdue=true]:text-warn-fg min-[1100px]:min-h-8 min-[1100px]:text-[12.5px]') }}>
    <x-crm.icon name="tasks" :size="14" />
    <span aria-hidden="true" x-text="label">{{ $labels['label'] }}</span>
    <span class="sr-only" x-text="sr">{{ $labels['sr'] }}</span>
</button>
