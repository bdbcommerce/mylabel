{{-- A receipt's badge (S12 spec §0): draft muted · waiting for approval warn (a label: draft + submitted_at) · returned warn flag · posted ok · cancelled bad. --}}
@if ($receipt->isWaiting())
    <x-crm.badge tone="warn" data-status="waiting">{{ __('purchasing.gr.waiting') }}</x-crm.badge>
@else
    <x-crm.badge :tone="['draft' => 'muted', 'posted' => 'ok', 'cancelled' => 'bad'][$receipt->status->value]" data-status="{{ $receipt->status->value }}">{{ $receipt->status->label() }}</x-crm.badge>
    @if ($receipt->isReturned())<x-crm.badge tone="warn" data-flag="returned">{{ __('purchasing.gr.returned') }}</x-crm.badge>@endif
@endif
@if ($receipt->self_approved)<x-crm.badge tone="warn" data-flag="self-approved">{{ __('purchasing.flags.self_approved') }}</x-crm.badge>@endif
