{{--
    An offer's 1C sync state (user, 2026-10-20): Waiting for 1C (info) / Synced (ok) / Sync problem (bad, unsynced
    for 24 h with failed pushes). Nothing is blocked by it. No state yet (never changed since the push was built) = nothing.
    $awaitingClient (S4): a website draft of a company under verification is never pushed: "Waiting for client verification".
    $awaitingCompany (S4 QA D1): a website offer of an approved company with no 1C id yet waits: "Waiting for the client in 1C".
--}}
@props(['state' => null, 'awaitingClient' => false, 'awaitingCompany' => false, 'awaitingOrder' => false, 'awaitingDelivery' => false, 'awaiting' => null])

{{-- $awaiting (S12): a never-flagged wait named by key: supplier (PO), purchase_order (receipt), receipt / provider (expense). --}}
@if ($awaiting !== null && $state === \App\Enums\SyncState::Pending)
    <x-crm.badge {{ $attributes->merge(['data-sync-state' => 'awaiting_'.$awaiting]) }} tone="muted"
                 title="{{ __('purchasing.one_c.awaiting.'.$awaiting) }}">{{ __('purchasing.one_c.awaiting.'.$awaiting) }}</x-crm.badge>
{{-- $awaitingDelivery (S11, review E12): an issued invoice whose delivery has no 1C realisation yet waits: "Waiting for the delivery in 1C". --}}
@elseif ($awaitingDelivery && $state === \App\Enums\SyncState::Pending)
    <x-crm.badge {{ $attributes->merge(['data-sync-state' => 'awaiting_delivery']) }} tone="muted"
                 title="{{ __('invoices.one_c.awaiting_delivery') }}">{{ __('invoices.one_c.awaiting_delivery') }}</x-crm.badge>
{{-- $awaitingOrder (S10): a completed delivery whose order has no 1C id yet waits: "Waiting for the order in 1C". --}}
@elseif ($awaitingOrder && $state === \App\Enums\SyncState::Pending)
    <x-crm.badge {{ $attributes->merge(['data-sync-state' => 'awaiting_order']) }} tone="muted"
                 title="{{ __('deliveries.ui.sync_awaiting_order') }}">{{ __('deliveries.ui.sync_awaiting_order') }}</x-crm.badge>
@elseif ($awaitingClient && $state instanceof \App\Enums\SyncState && $state !== \App\Enums\SyncState::Synced)
    <x-crm.badge {{ $attributes->merge(['data-sync-state' => 'awaiting_client']) }} tone="muted"
                 title="{{ __('website.crm.sync_awaiting_client') }}">{{ __('website.crm.sync_awaiting_client') }}</x-crm.badge>
@elseif ($awaitingCompany && $state instanceof \App\Enums\SyncState && $state !== \App\Enums\SyncState::Synced)
    <x-crm.badge {{ $attributes->merge(['data-sync-state' => 'awaiting_company']) }} tone="muted"
                 title="{{ __('website.crm.sync_awaiting_company') }}">{{ __('website.crm.sync_awaiting_company') }}</x-crm.badge>
@elseif ($state instanceof \App\Enums\SyncState)
    <x-crm.badge {{ $attributes->merge(['data-sync-state' => $state->value]) }}
                 :tone="['pending' => 'info', 'synced' => 'ok', 'failed' => 'bad'][$state->value]"
                 title="{{ __('crm.sync.document_state.'.$state->value) }}">{{ __('crm.sync.document_state.'.$state->value) }}</x-crm.badge>
@endif
