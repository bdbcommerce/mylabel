{{--
    "To be invoiced" (spec Q2, §3.1; admin, finance): Basis (delivery / service-only order / remaining services / S14 service ticket) · Client
    · Order · Completed · Estimate (accepted qty × order prices, plus services that would be ticked) · Create invoice.
    Oldest first. Creating opens the draft.
--}}
@php($kindLabel = fn (array $row) => match ($row['kind']) {
    'delivery' => $row['delivery']->number,
    'service_only' => __('invoices.queue.service_only'),
    'service_ticket' => $row['ticket']->number,
    default => __('invoices.queue.remaining'),
})
@php($createCall = fn (array $row) => match ($row['kind']) {
    'delivery' => '$wire.createDeliveryInvoice('.\Illuminate\Support\Js::from($row['delivery']->id).')',
    'service_ticket' => '$wire.createTicketInvoice('.\Illuminate\Support\Js::from($row['ticket']->id).')',
    default => '$wire.createServicesInvoice('.\Illuminate\Support\Js::from($row['order']->id).')',
})
@if ($rows->isEmpty())
    <div class="px-4 py-12 text-center" data-empty="queue">
        <p class="font-semibold">{{ __('invoices.queue.empty') }}</p>
    </div>
@else
    <ul class="divide-y divide-line @4xl:hidden" data-to-bill-cards>
        @foreach ($rows as $row)
            <li class="px-3 py-3.5" wire:key="to-bill-card-{{ $row['key'] }}" data-to-bill="{{ $row['kind'] }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-mono font-semibold">{{ match ($row['kind']) { 'delivery' => $row['delivery']->number, 'service_ticket' => $row['ticket']->number, default => $row['order']->number } }}</span>
                    <x-crm.badge tone="muted">{{ __("invoices.queue.kinds.{$row['kind']}") }}</x-crm.badge>
                </div>
                <div class="mt-0.5 text-sm">{{ $row['company']?->displayName() }}</div>
                <div class="mt-1 text-xs text-ink-soft">{{ trans_choice('invoices.queue.lines', $row['lines'], ['count' => $row['lines']]) }} · {{ $row['completed_at'] ? \Illuminate\Support\Carbon::parse($row['completed_at'])->translatedFormat('j M') : '—' }}</div>
                <div class="mt-1 text-sm">{{ __('invoices.queue.estimate_short') }} <b><x-crm.money :amount="$row['estimate']" /></b></div>
                <button type="button" x-on:click="{{ $createCall($row) }}" wire:loading.attr="disabled"
                        class="mt-2 inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark" data-action="create-invoice">
                    <x-crm.icon name="invoices" :size="15" /> {{ $row['kind'] === 'remaining' ? __('invoices.actions.remaining_services') : __('invoices.actions.create') }}
                </button>
            </li>
        @endforeach
    </ul>
    <div class="hidden @4xl:block">
        <table class="w-full table-fixed border-collapse text-[13px]" data-to-bill-table>
            <colgroup><col class="w-[20%]"><col class="w-[22%]"><col class="w-[14%]"><col class="w-[12%]"><col class="w-[14%]"><col class="w-[18%]"></colgroup>
            <thead>
                <tr>
                    @foreach (['basis', 'client', 'order', 'completed', 'estimate', 'action'] as $column)
                        <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => $column === 'estimate']) wire:key="queue-col-{{ $column }}">{{ __("invoices.queue.columns.{$column}") }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr class="border-b border-line align-top last:border-b-0" wire:key="to-bill-{{ $row['key'] }}" data-to-bill="{{ $row['kind'] }}">
                        <td class="px-3 py-3"><span class="font-mono font-semibold">{{ $kindLabel($row) }}</span><span class="block text-xs text-ink-soft">{{ trans_choice('invoices.queue.lines', $row['lines'], ['count' => $row['lines']]) }}</span></td>
                        <td class="px-3 py-3 break-words">{{ $row['company']?->displayName() }}</td>
                        <td class="px-3 py-3">@if ($row['order'] !== null)<a href="{{ route('crm.orders.show', $row['order']) }}" class="font-mono text-primary hover:underline">{{ $row['order']->number }}</a>@else<span class="text-ink-soft">—</span>@endif</td>
                        <td class="px-3 py-3">{{ $row['completed_at'] ? \Illuminate\Support\Carbon::parse($row['completed_at'])->translatedFormat('j M Y') : '—' }}</td>
                        <td class="px-3 py-3 text-right font-semibold"><x-crm.money :amount="$row['estimate']" :currency="false" /></td>
                        <td class="px-3 py-3">
                            <button type="button" x-on:click="{{ $createCall($row) }}" wire:loading.attr="disabled"
                                    class="inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-3 text-[13px] font-semibold text-white hover:bg-primary-dark" data-action="create-invoice">
                                {{ $row['kind'] === 'remaining' ? __('invoices.actions.remaining_services') : __('invoices.actions.create') }}
                            </button>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
