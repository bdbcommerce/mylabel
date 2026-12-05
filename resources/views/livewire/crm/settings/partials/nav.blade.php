{{-- Settings sub-navigation: a list on desktop, a select on phones (one task per page). --}}
@php($pages = ['company' => 'crm.settings', 'offer_templates' => 'crm.settings.offer-templates', 'contracts' => 'crm.settings.contracts', 'purchasing' => 'crm.settings.purchasing', 'drawings' => 'crm.settings.drawings', 'service' => 'crm.settings.service', 'stock' => 'crm.settings.stock'])
{{-- Each settings page passes its own $activePage: a Livewire update request has no settings route (QA m2). --}}
@php($activePage = $activePage ?? match (true) {
    request()->routeIs('crm.settings.offer-templates*') => 'offer_templates',
    request()->routeIs('crm.settings.contracts') => 'contracts',
    request()->routeIs('crm.settings.drawings') => 'drawings',
    request()->routeIs('crm.settings.purchasing') => 'purchasing',
    request()->routeIs('crm.settings.service') => 'service',
    request()->routeIs('crm.settings.stock') => 'stock',
    default => 'company',
})
<div class="mb-4 lg:mb-0">
    <label for="settings-page" class="sr-only">{{ __('crm.settings.nav_label') }}</label>
    <select id="settings-page" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base lg:hidden"
            x-data x-on:change="window.location = $event.target.value">
        @foreach ($pages as $page => $route)
            <option value="{{ route($route) }}" @selected($page === $activePage)>{{ __("crm.settings.nav.{$page}") }}</option>
        @endforeach
    </select>
    <nav class="hidden flex-col gap-1 lg:flex" aria-label="{{ __('crm.settings.nav_label') }}">
        @foreach ($pages as $page => $route)
            <a href="{{ route($route) }}" @if ($page === $activePage) aria-current="page" @endif
               @class([
                   'rounded-lg px-3 py-2 text-sm',
                   'bg-primary-light font-semibold text-primary-dark' => $page === $activePage,
                   'text-ink-soft hover:bg-muted-bg' => $page !== $activePage,
               ])>{{ __("crm.settings.nav.{$page}") }}</a>
        @endforeach
    </nav>
</div>
