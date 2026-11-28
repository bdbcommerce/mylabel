<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.orders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.orders') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $order->number }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror

    <x-crm.document-page storage-key="crm-order-panel-open">
        <x-slot:title><span class="font-mono">{{ $order->number }}</span></x-slot:title>

        <x-slot:badges>
            @include('livewire.crm.orders.partials.status-badges', ['order' => $order])
        </x-slot:badges>
        <x-slot:barExtra><x-crm.tasks-count :record="$order" /></x-slot:barExtra>

        <x-slot:total><x-crm.money :amount="$order->total" /></x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.orders.partials.actions', ['order' => $order, 'quick' => false])
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.orders.partials.sections', ['order' => $order, 'quick' => false])
        </x-slot:sections>

        @if ($order->needsManualOneCCancel())
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-cancel-in-1c-banner>
                <b>{{ __('orders.one_c.cancel_by_hand_title') }}</b> {{ __('orders.one_c.cancel_by_hand_body', ['number' => $order->external_1c_number ?? $order->number]) }}
            </div>
        @elseif ($order->status === \App\Enums\OrderStatus::Accepted)
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft">{{ __('orders.locked_hint') }}</div>
        @endif

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2></div>
            @include('livewire.crm.orders.partials.lines', ['order' => $order, 'quick' => false])
        </section>
    </x-crm.document-page>
</div>
