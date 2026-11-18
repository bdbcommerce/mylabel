{{-- S12b spec §2: the section tab bar (one sidebar item), each tab with its own "waiting for me" count. --}}
@php($queues = \App\Services\Investments\InvestmentQueues::for(auth()->user()))
@php($tabs = [
    'agreements' => ['route' => 'crm.investments', 'count' => $queues['agreements']],
    'carry' => ['route' => 'crm.investments.carry-items', 'count' => $queues['carry']],
    'payouts' => ['route' => 'crm.investments.payouts', 'count' => $queues['payouts']],
])
<nav class="mb-4 grid grid-cols-3 gap-1 rounded-[12px] border border-line bg-white p-1 sm:inline-flex sm:gap-0.5" aria-label="{{ __('crm.nav.investments') }}" data-investments-subnav>
    @foreach ($tabs as $key => $tab)
        <a href="{{ route($tab['route']) }}" @if ($current === $key) aria-current="page" @endif
           @class(['inline-flex min-h-11 items-center justify-center gap-1.5 rounded-[9px] px-2 text-center text-[13px] font-semibold sm:min-h-9 sm:px-3.5', 'bg-primary-light text-primary-dark' => $current === $key, 'text-ink-soft hover:bg-muted-bg' => $current !== $key])>
            <span>{{ __("investments_ui.subnav.{$key}") }}</span>
            @if ($tab['count'] > 0)<span class="rounded-full bg-primary px-1.5 text-[11px] text-white">{{ $tab['count'] }}<span class="sr-only"> {{ __('investments_ui.subnav.waiting') }}</span></span>@endif
        </a>
    @endforeach
</nav>
