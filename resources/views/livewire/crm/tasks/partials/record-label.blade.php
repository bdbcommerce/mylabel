{{--
    A task's linked record (spec screen 12 gallery): openable → type + link (+ client · status); not openable → type +
    number + status as plain text, never a client name or an amount; a company out of reach → "Kompaniya (ruxsat
    yoʻq)"; deleted / archived → marked, no link. $label = ManagesTasks::recordView().
--}}
@if ($label === null)
    <span class="text-ink-soft">—</span>
@else
    <span class="flex min-w-0 flex-wrap items-baseline gap-x-1.5" data-record-label="{{ $label['openable'] ? 'link' : 'plain' }}">
        <span class="text-[11px] font-bold tracking-wide text-ink-soft uppercase">{{ $label['type_label'] }}</span>
        @if ($label['openable'] && $label['url'])
            <a href="{{ $label['url'] }}" @class(['inline-flex min-h-11 min-w-0 items-center font-semibold sm:min-h-0 text-primary [overflow-wrap:anywhere] hover:underline', 'font-mono' => ! in_array($label['type'], ['company', 'lead'], true)])>{{ match ($label['type']) { 'company' => $label['label'], 'lead', 'tender' => \Illuminate\Support\Str::after($label['label'], $label['type_label'].' '), default => $label['number'] ?? $label['label'] } }}</a>
        @elseif ($label['type'] === 'company')
            <span class="min-w-0 [overflow-wrap:anywhere]">{{ $label['label'] }}</span>
        @else
            <span class="min-w-0 font-mono [overflow-wrap:anywhere]">{{ $label['number'] ?? $label['label'] }}</span>
        @endif
        @if ($label['deleted'] && $label['type'] !== 'company')<x-crm.badge tone="muted">{{ __('tasks_ui.record.deleted') }}</x-crm.badge>@endif
        @if ($label['archived'] && $label['type'] !== 'company')<x-crm.badge tone="muted">{{ __('tasks_ui.record.archived') }}</x-crm.badge>@endif
    </span>
    @php($sub = collect([$label['openable'] ? ($label['client'] ?? null) : null, $label['type'] !== 'company' ? $label['status'] : null])->filter()->implode(' · '))
    @if ($sub !== '')
        <span class="mt-0.5 block text-xs break-words text-ink-soft">{{ $sub }}</span>
    @endif
@endif
