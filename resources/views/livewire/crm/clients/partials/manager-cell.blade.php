@if ($company->manager_id === null)
    <span class="text-ink-soft italic">{{ __('companies.list.unassigned') }}</span>
@elseif ((int) $company->manager_id === auth()->id())
    <b>{{ __('companies.list.you') }}</b>
@else
    {{ $company->manager?->name ?? '—' }}
@endif
