{{-- Status badge + flags of a supplier invoice (spec §0); $invoice. --}}
<x-crm.badge :tone="$invoice->status->tone()" data-status="{{ $invoice->status->value }}">{{ $invoice->status->label() }}</x-crm.badge>
@foreach (\App\Livewire\Crm\Purchasing\SupplierInvoices\InvoiceFlags::for($invoice) as $flag)
    <x-crm.badge :tone="$flag['tone']" data-flag="{{ $flag['key'] }}" wire:key="flag-{{ $invoice->id }}-{{ $flag['key'] }}">{{ $flag['label'] }}</x-crm.badge>
@endforeach
