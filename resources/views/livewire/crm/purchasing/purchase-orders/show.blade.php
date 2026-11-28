@php($facts = \App\Livewire\Crm\Purchasing\PurchaseOrderFacts::for($purchaseOrder))
@php($money = \App\Services\Documents\PurchaseOrderView::showsMoney(auth()->user(), $purchaseOrder))
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.purchase-orders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.purchase-orders') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $purchaseOrder->number }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    <x-crm.document-page storage-key="crm-po-panel-open">
        <x-slot:title><span class="font-mono">{{ $purchaseOrder->number }}</span></x-slot:title>

        <x-slot:badges>
            @include('livewire.crm.purchasing.purchase-orders.partials.badges', ['purchaseOrder' => $purchaseOrder])
        </x-slot:badges>
        <x-slot:barExtra><x-crm.tasks-count :record="$purchaseOrder" /></x-slot:barExtra>

        <x-slot:total>
            @if ($money)
                <x-crm.money :amount="$purchaseOrder->total" class="text-[15px] font-bold" data-bar-total />
            @else
                <span class="text-[13px] font-semibold" data-bar-expected>{{ __('purchasing.po.expected_short', ['date' => $purchaseOrder->expected_at?->translatedFormat('j M') ?? __('purchasing.po.no_date')]) }}</span>
            @endif
        </x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.purchasing.purchase-orders.partials.actions', ['purchaseOrder' => $purchaseOrder, 'facts' => $facts])
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.purchasing.purchase-orders.partials.sections', ['purchaseOrder' => $purchaseOrder, 'quick' => false])
        </x-slot:sections>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2>
                <span class="text-[13px] text-ink-soft">{{ $purchaseOrder->company?->displayName() }}</span>
            </div>
            @include('livewire.crm.purchasing.purchase-orders.partials.lines', ['purchaseOrder' => $purchaseOrder, 'facts' => $facts])
        </section>
    </x-crm.document-page>
</div>
