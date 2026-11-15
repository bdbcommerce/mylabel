<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.overview') }} / {{ __('crm.nav.dashboard') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __($this->greetingKey(), ['name' => $firstName]) }}</h1>
        </div>
    </div>

    {{-- Stats stay as placeholders until Orders/Products/Deliveries exist — no invented numbers. --}}
    <section class="mb-5.5 grid grid-cols-1 gap-3.5 min-[481px]:grid-cols-2 min-[901px]:grid-cols-4">
        @foreach (['orders_today', 'revenue_month', 'low_stock', 'pending_deliveries'] as $stat)
            <div class="rounded-[14px] border border-line bg-white px-4.5 py-4" wire:key="stat-{{ $stat }}">
                <div class="text-xs font-semibold tracking-wide text-ink-soft uppercase">{{ __("crm.dashboard.stats.{$stat}") }}</div>
                <div class="mt-1.5 text-2xl font-bold text-ink-soft">—</div>
                <div class="mt-1.5 text-xs font-semibold text-ink-soft">{{ __('crm.dashboard.no_data') }}</div>
            </div>
        @endforeach
    </section>

    <section class="grid grid-cols-1 gap-4 min-[901px]:grid-cols-[2fr_1fr]">
        <div class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex items-center justify-between border-b border-line px-4.5 py-4">
                <h2 class="text-[15px] font-bold">{{ __('crm.dashboard.recent_orders') }}</h2>
                @can('orders.view')
                    <a href="{{ route('crm.orders') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary sm:min-h-0 sm:text-[13px]">{{ __('crm.dashboard.view_all') }}</a>
                @endcan
            </div>
            <x-crm.empty-state icon="orders" :title="__('crm.dashboard.no_orders_title')" :hint="__('crm.dashboard.no_orders_hint')" />
        </div>

        <div class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex items-center justify-between border-b border-line px-4.5 py-4">
                <h2 class="text-[15px] font-bold">{{ __('crm.dashboard.sync_status') }}</h2>
            </div>
            @foreach (['products_stock', 'orders_export', 'mini_app', 'ocr_bot'] as $integration)
                <div class="flex items-center justify-between gap-2.5 border-b border-line px-4.5 py-3.5 last:border-b-0" wire:key="sync-{{ $integration }}">
                    <div>
                        <div class="text-[13px] font-semibold">{{ __("crm.dashboard.integrations.{$integration}") }}</div>
                        <div class="mt-0.5 text-xs text-ink-soft">{{ __('crm.dashboard.not_configured') }}</div>
                    </div>
                    <span class="size-[9px] flex-none rounded-full bg-slate-300" aria-hidden="true"></span>
                </div>
            @endforeach
        </div>
    </section>
</div>
