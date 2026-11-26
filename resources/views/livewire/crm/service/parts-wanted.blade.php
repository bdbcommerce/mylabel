<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.purchasing') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.service-parts') }}</h1>
            <p class="mt-1 text-[13px] text-ink-soft">{{ __('service_ui.parts.intro') }}</p>
        </div>
        @can('purchase-orders.manage')
            <a href="{{ route('crm.purchase-orders.create') }}" class="inline-flex min-h-11 items-center gap-2 rounded-[9px] border border-line bg-white px-4 text-[13px] font-semibold hover:bg-muted-bg">+ {{ __('service_ui.parts.new_po') }}</a>
        @endcan
    </div>

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap gap-2 border-b border-line px-3 py-3 sm:px-4.5">
            @foreach (['uncovered', 'all'] as $chip)
                <button type="button" wire:click="setFilter('{{ $chip }}')" class="{{ $chipClass($filter === $chip) }}" aria-pressed="{{ $filter === $chip ? 'true' : 'false' }}" data-chip="{{ $chip }}">{{ __("service_ui.parts.chips.{$chip}") }}</button>
            @endforeach
        </div>

        @if ($this->rows->isEmpty())
            <div class="px-4 py-12 text-center" data-empty><p class="font-semibold">{{ __('service_ui.parts.empty') }}</p></div>
        @else
            <ul class="divide-y divide-line">
                @foreach ($this->rows as $row)
                    @php($days = $row['since'] ? (int) $row['since']->copy()->startOfDay()->diffInDays(today()) : 0)
                    <li class="grid gap-2 px-4 py-3 text-sm sm:px-4.5 @3xl:grid-cols-[1fr_8rem_10rem_12rem] @3xl:items-center" wire:key="part-{{ $row['product_id'] }}" data-part-row>
                        <div class="min-w-0"><span class="font-semibold break-words">{{ $row['name'] }}</span><span class="block font-mono text-xs text-ink-soft">{{ $row['sku'] }}</span>
                            <span class="mt-0.5 block text-[12.5px] text-ink-soft">
                                @foreach ($row['tickets'] as $ticket)
                                    @if (in_array($ticket['id'], $visible, true))<a href="{{ route('crm.service-tickets.show', $ticket['id']) }}" class="font-mono text-primary hover:underline" data-ticket-link>{{ $ticket['number'] }}</a>@else<span class="font-mono" data-ticket-plain>{{ $ticket['number'] }}</span>@endif{{ $loop->last ? '' : ', ' }}
                                @endforeach
                            </span></div>
                        <div class="font-semibold">{{ __('service_ui.parts.short', ['qty' => \App\Services\Documents\OfferDocument::quantity($row['qty']).' '.\App\Models\Product::unitLabel($row['unit'])]) }}</div>
                        <div><x-crm.badge :tone="$days >= $flagDays ? 'bad' : 'warn'">{{ __('service_ui.flags.parts_days', ['days' => $days]) }}</x-crm.badge></div>
                        <div class="text-[12.5px]">@if (! empty($hints[$row['product_id']]))<span class="font-semibold text-expected" data-expected>{{ $hints[$row['product_id']] }}</span>@else<span class="text-ink-soft">{{ __('service_ui.parts.no_po') }}</span>@endif</div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
