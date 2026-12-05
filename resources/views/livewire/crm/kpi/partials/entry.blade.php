{{-- One card of the KPI grid: a plan KPI (x-crm.kpi-card) or a computed measure (x-crm.kpi-measure-card). $suffix keeps ids unique when the card is drawn twice (phone list + grid). --}}
@if ($entry['kind'] === 'plan')
    <x-crm.kpi-card :code="$entry['card']['code']" :kpi="$entry['card']['kpi']" :mode="$entry['card']['mode']" :id="'kpi-card-'.$entry['code'].$suffix" />
@else
    <x-crm.kpi-measure-card :measure="$entry['measure']" :weight="$entry['measure']['info_only'] ?? false ? ($person['weights'][$entry['code']] ?? null) : ($entry['measure']['weight'] ?? null)"
                            :short-badge="$person['all_info']" :id="'kpi-measure-'.$entry['code'].$suffix" :listable="$listable ?? true" />
@endif
