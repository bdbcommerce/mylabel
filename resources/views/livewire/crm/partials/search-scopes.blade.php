<div class="mt-3 flex flex-wrap items-center gap-1.5 text-xs" data-search-scopes>
    <span class="text-ink-soft">{{ __('crm.search.scope') }}</span>
    @foreach ($scopes as $scope)
        <span class="rounded-full bg-muted-bg px-2 py-0.5 font-semibold text-muted-fg">{{ $scope }}</span>
    @endforeach
</div>
