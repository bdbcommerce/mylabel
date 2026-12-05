{{-- Team drill-down (S15a spec screen 4 person / unassigned): breadcrumb back to Team, the month kept. --}}
<div>
    <div class="mb-4">
        <nav class="text-[13px] text-ink-soft" aria-label="{{ __('kpi_ui.team.breadcrumb') }}"><a href="{{ route('crm.kpi.team', ['month' => $month]) }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0" data-back-to-team>{{ __('crm.nav.kpi') }} · {{ __('kpi_ui.sections.team') }}</a> ›</nav>
        <h1 class="mt-1 text-[22px] font-bold">
            @if ($subject){{ $subjectName }}@if ($roles !== [])<span class="text-[14px] font-semibold text-ink-soft"> · {{ collect($roles)->map(fn ($role) => mb_strtolower(__("crm.roles.{$role}")))->implode(', ') }}</span>@endif
            @else{{ __('kpi_ui.team.unassigned_title') }}@endif
        </h1>
    </div>

    @include('livewire.crm.kpi.partials.sections', ['current' => 'team'])
    @include('livewire.crm.kpi.partials.month-bar')

    @if ($subject)
        <div class="mb-4 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-[13px] text-info-fg" role="note" data-viewing>{{ __('kpi_ui.viewing', ['name' => $subjectName]) }}</div>
        @if (($person['entries'] ?? $person['cards']) !== [])
            @include('livewire.crm.kpi.partials.cards')
        @endif
    @else
        <div class="mb-4 rounded-[11px] bg-muted-bg px-4 py-3 text-[13px] text-ink-soft" role="note" data-unassigned-note>{{ __('kpi_ui.team.unassigned_note') }}</div>
    @endif

    @if ($person)@include('livewire.crm.kpi.partials.list-switch')@endif
    @if ($items !== null)
        @include('livewire.crm.kpi.partials.measure-items')
    @else
        @include('livewire.crm.kpi.partials.ledger')
    @endif
</div>
