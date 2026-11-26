{{-- The stock state of one ticket line (screen 5 "Ombor"): service, reserved on save, short (+ expected), consumed. --}}
@if ($line['kind'] !== 'part')
    <span class="text-ink-soft">{{ __('service_ui.lines.service') }}</span>
@elseif ($item === null)
    <span class="text-ink-soft">{{ __('service_ui.lines.on_save') }}</span>
@elseif ($item->isShort())
    <span class="font-semibold text-warn-fg">{{ __('service_ui.lines.short') }}</span>
    @if (! empty($expected[$item->product_id]))<span class="block font-semibold text-expected" data-expected>{{ $expected[$item->product_id] }}</span>@endif
@elseif ($ticket->status === \App\Enums\ServiceTicketStatus::Closed)
    <span class="text-ink-soft">{{ __('service_ui.lines.consumed') }}</span>
@else
    <span class="text-ok-fg">{{ __('service_ui.lines.reserved', ['qty' => \App\Services\Documents\OfferDocument::quantity((float) $item->reservations->where('status', \App\Enums\ReservationStatus::Active)->sum('qty'))]) }}</span>
    <span class="block text-ink-soft">{{ __('service_ui.lines.more_in_stock', ['qty' => \App\Services\Documents\OfferDocument::quantity(max(0, (float) ($available[$item->product_id] ?? 0)))]) }}</span>
@endif
