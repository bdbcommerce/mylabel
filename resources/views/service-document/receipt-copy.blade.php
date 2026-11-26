@include('service-document.header', ['title' => __('service_ui.print.receipt_title'), 'copy' => $copy])
<div class="grid">
    <div>
        <div class="label">{{ __('service_ui.fields.client') }}</div>
        <strong>{{ $ticket->company?->legal_name ?? $ticket->company?->displayName() }}</strong><br>
        @if ($ticket->contact){{ $ticket->contact->name }}@if ($ticket->contact->phone), {{ \App\Services\Settings\CompanyDetails::formatPhone($ticket->contact->phone) ?? $ticket->contact->phone }}@endif @endif
    </div>
    <div>
        <div class="label">{{ __('service_ui.strip.unit') }}</div>
        <strong>{{ $ticket->equipment?->displayName() ?? '—' }}</strong><br>
        @if ($ticket->equipment)<span class="muted">S/N {{ $ticket->equipment->serial_number }}</span>@endif
    </div>
</div>
<div class="box"><span class="label">{{ __('service_ui.fields.fault') }}</span><br>{{ $ticket->reported_fault }}</div>
<div class="grid">
    <div><span class="label">{{ __('service_ui.create.accessories') }}</span><br>{{ $ticket->accessories ?: '—' }}</div>
    <div><span class="label">{{ __('service_ui.create.condition') }}</span><br>{{ $ticket->intake_condition ?: '—' }}</div>
</div>
<div class="box"><strong>{{ __('service_ui.print.warranty') }}:</strong> {{ $warranty }} · {{ $ticket->billing->label() }}</div>
@if ($feeText)<div class="muted" data-fee-text><strong>{{ __('service_ui.print.fee') }}:</strong> {{ $feeText }}</div>@endif
@if ($storageText)<div class="muted" data-storage-text><strong>{{ __('service_ui.print.storage') }}:</strong> {{ $storageText }}</div>@endif
<div class="signs">
    <div><strong>{{ __('service_ui.print.received_by') }}</strong><div class="label" style="margin-top:6px">{{ __('deliveries.note.full_name') }}</div><div class="line"></div><div class="label">{{ __('deliveries.note.signature') }}</div><div class="line"></div></div>
    <div><strong>{{ __('service_ui.print.handed_by') }}</strong><div class="label" style="margin-top:6px">{{ __('deliveries.note.full_name') }}</div><div class="line"></div><div class="label">{{ __('deliveries.note.signature') }}</div><div class="line"></div></div>
</div>
