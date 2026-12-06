{{--
    My KPI (S15a spec screens 2, 3, 8A–C). $layout: sales | tech | measures | fact | admin. Only the viewer's own figures.
--}}
<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.overview') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ $layout === 'admin' ? __('crm.nav.kpi') : __('kpi_ui.sections.mine') }}</h1>
    </div>

    @include('livewire.crm.kpi.partials.sections', ['current' => 'mine'])

    @include('livewire.crm.kpi.partials.month-bar')

        @if ($layout === 'admin')
            <div class="mb-4 rounded-[11px] border border-blue-200 bg-info-bg px-4 py-3 text-[13px] text-info-fg" role="note" data-admin-info><b>{{ __('kpi_ui.badges.info_only') }}.</b> {{ __('kpi_ui.admin_info') }}</div>
            @include('livewire.crm.kpi.partials.company', ['company' => $company, 'info' => true, 'teamLink' => route('crm.kpi.team', ['month' => $month])])
            @if (($person['entries'] ?? $person['cards']) !== [])
                @include('livewire.crm.kpi.partials.cards')
            @endif
        @else
            @include('livewire.crm.kpi.partials.cards')
        @endif

        @include('livewire.crm.kpi.partials.list-switch')
        @if ($items !== null)
            @include('livewire.crm.kpi.partials.measure-items')
        @elseif ($ledger !== null)
            @include('livewire.crm.kpi.partials.ledger')
        @endif
</div>
