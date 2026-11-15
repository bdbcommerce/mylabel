{{--
    Documents (spec §6): tiles linking to the filtered lists (own-records scope applies: counts are what the viewer may
    open), the 10 latest offers and orders, and the client's sales contracts (moved here from the old card).
--}}
@php($counts = $this->counts)
@php($tile = 'flex min-h-20 flex-col justify-between rounded-[14px] border border-line bg-white px-4 py-3 text-sm')
@php($scoped = ! auth()->user()->hasAnyRole(config('crm.document_visibility.offers', [])))
<div class="flex flex-col gap-4">
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5" data-document-tiles>
        @if (isset($counts['offers']))
            <a href="{{ route('crm.offers', ['company' => $company->id]) }}" class="{{ $tile }} hover:border-primary" data-tile="offers">
                <span class="font-semibold">{{ __('crm.nav.offers') }}</span>
                <span class="text-ink-soft">{{ __('companies.documents.total_open', ['total' => $counts['offers']['total'], 'open' => $counts['offers']['open']]) }}@if ($scoped) · {{ __('companies.documents.yours') }}@endif</span>
            </a>
        @endif
        @if (isset($counts['orders']))
            <a href="{{ route('crm.orders', ['company' => $company->id]) }}" class="{{ $tile }} hover:border-primary" data-tile="orders">
                <span class="font-semibold">{{ __('crm.nav.orders') }}</span>
                <span class="text-ink-soft">{{ __('companies.documents.total_open', ['total' => $counts['orders']['total'], 'open' => $counts['orders']['open']]) }}</span>
            </a>
        @endif
        @foreach ($company->is_supplier && $can['supplier'] ? ['deliveries', 'invoices', 'purchase_orders', 'goods_receipts', 'supplier_invoices'] : ['deliveries', 'invoices'] as $coming)
            <div class="{{ $tile }} border-dashed text-ink-soft" wire:key="coming-{{ $coming }}">
                <span class="font-semibold">{{ __('companies.documents.coming.'.$coming) }}</span>
                <span>{{ __('crm.nav.soon') }}</span>
            </div>
        @endforeach
    </div>

    <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="ld-title">
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
            <h2 id="ld-title" class="text-[15px] font-bold">{{ __('companies.documents.latest') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('companies.documents.latest_hint') }}</p>
        </div>
        @if ($this->latestDocuments->isEmpty())
            <div class="px-4 py-6 text-sm text-ink-soft sm:px-4.5">
                {{ __('companies.documents.none') }}
                @if ($can['newOffer'])<a href="{{ route('crm.offers.create', ['company' => $company->id]) }}" class="ml-1 font-semibold text-primary hover:underline">+ {{ __('companies.actions.new_offer') }}</a>@endif
            </div>
        @else
            <ul class="divide-y divide-line">
                @foreach ($this->latestDocuments as $document)
                    @php($isOffer = $document instanceof \App\Models\Offer)
                    <li wire:key="doc-{{ $document->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm sm:px-4.5 sm:text-[13px]">
                        <span class="w-16 text-ink-soft">{{ $isOffer ? __('companies.documents.offer') : __('companies.documents.order') }}</span>
                        <a href="{{ $isOffer ? route('crm.offers.show', $document) : route('crm.orders.show', $document) }}" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0" data-document-link>{{ $document->number }}</a>
                        <x-crm.badge :tone="$document->status->tone()">{{ $document->status->label() }}</x-crm.badge>
                        <span class="text-ink-soft">{{ $document->created_at?->translatedFormat('j M Y') }}</span>
                        <x-crm.money :amount="$document->total" class="ml-auto font-semibold" />
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($company->is_client)
        @php($contracts = $this->contracts)
        @php($visibleContracts = $showAllContracts ? $contracts : $contracts->take(5))
        <section class="overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="cn-title">
            <h2 id="cn-title" class="px-4 pt-3.5 pb-2 text-[15px] font-bold sm:px-4.5">{{ __('orders.client.contracts') }} <span class="font-normal text-ink-soft">{{ $contracts->count() }}</span></h2>
            @if ($contracts->isEmpty())
                <p class="px-4 pb-4 text-sm text-ink-soft sm:px-4.5">{{ __('orders.client.no_contracts') }}</p>
            @else
                <ul class="divide-y divide-line border-t border-line" data-contract-list>
                    @foreach ($visibleContracts as $contract)
                        <li wire:key="contract-{{ $contract->id }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm sm:px-4.5 sm:text-[13px]">
                            <span class="font-mono font-semibold">{{ $contract->number }}</span>
                            <span class="text-ink-soft">{{ $contract->contract_date->format('d.m.Y') }}</span>
                            <x-crm.badge tone="muted">{{ $contract->typeLabel() }}</x-crm.badge>
                            <x-crm.sync-badge :state="$contract->sync_state" />
                            @can('orders.view')
                                <a href="{{ route('crm.orders', ['contract' => $contract->id]) }}" class="ml-auto inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0">{{ trans_choice('orders.client.orders_count', $contract->orders_count, ['count' => $contract->orders_count]) }}</a>
                            @else
                                <span class="ml-auto text-ink-soft">{{ trans_choice('orders.client.orders_count', $contract->orders_count, ['count' => $contract->orders_count]) }}</span>
                            @endcan
                        </li>
                    @endforeach
                </ul>
                @if ($contracts->count() > 5)
                    <div class="border-t border-line px-4 py-2 sm:px-4.5">
                        <button type="button" wire:click="$toggle('showAllContracts')" class="inline-flex min-h-11 cursor-pointer items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">
                            {{ $showAllContracts ? __('orders.client.show_fewer') : __('orders.client.show_all', ['count' => $contracts->count()]) }}
                        </button>
                    </div>
                @endif
            @endif
        </section>
    @endif
</div>
