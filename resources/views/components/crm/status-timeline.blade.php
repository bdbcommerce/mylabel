{{--
    A document's status history, oldest first. $statuses is the document's status enum class.
    Entries with an event (archived / restored / deleted) are not status changes: they show the event.
    $createdFrom = ['number' => source document number, 'url' => link or null when the viewer may not open it]:
    the creation entry whose comment is that number (an order made from an offer) reads "Created from offer …".
--}}
@props(['history', 'statuses', 'createdFrom' => null])

<ol {{ $attributes->class('space-y-3 px-4 py-4 sm:px-4.5') }}>
    @foreach ($history as $entry)
        @php($status = $statuses::tryFrom($entry->to_status))
        @php($isCreatedFrom = $createdFrom !== null && $entry->from_status === null && $entry->comment === $createdFrom['number'])
        @php($byCustomer = $entry->source === \App\Enums\StatusChangeSource::CustomerLink)
        @php($meta = $entry->meta ?? [])
        <li wire:key="history-{{ $entry->id }}" class="flex gap-3 text-sm sm:text-[13px]" @if ($byCustomer) data-customer-acceptance @endif>
            <span @class(['mt-1.5 size-2 flex-none rounded-full', 'bg-green-600' => $byCustomer, 'bg-primary' => ! $byCustomer && $entry->event === null, 'bg-slate-300' => $entry->event !== null])></span>
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <x-crm.badge :tone="$status?->tone() ?? 'muted'">{{ $status?->label() ?? $entry->to_status }}</x-crm.badge>
                    @if ($entry->event)
                        <span class="font-semibold">{{ $entry->event->label() }}</span>
                    @endif
                    <span class="text-ink-soft">{{ $entry->created_at?->translatedFormat('j M Y, H:i') }}</span>
                </div>
                @if ($byCustomer && $entry->from_status !== null)
                    <div class="mt-0.5 font-semibold">{{ __('crm.offer_ui.history.accepted_by_customer') }}</div>
                    <div class="mt-0.5 break-words">
                        {{ $meta['customer_name'] ?? '—' }}@if (! empty($meta['customer_phone'])) · <a href="tel:+{{ $meta['customer_phone'] }}" class="text-primary hover:underline">{{ \App\Services\Settings\CompanyDetails::formatPhone($meta['customer_phone']) }}</a>@endif
                    </div>
                    @if (! empty($meta['ip']) || ! empty($meta['user_agent']))
                        <div x-data="{ more: false }" class="mt-1">
                            <button type="button" x-on:click="more = ! more" x-bind:aria-expanded="more.toString()" aria-expanded="false" aria-controls="history-tech-{{ $entry->id }}"
                                    class="inline-flex min-h-11 cursor-pointer items-center text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('crm.offer_ui.history.tech_details') }}</button>
                            <dl id="history-tech-{{ $entry->id }}" x-show="more" x-cloak class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-[12.5px] text-ink-soft">
                                <dt>{{ __('crm.offer_ui.history.ip') }}</dt><dd class="font-mono break-all">{{ $meta['ip'] ?? '—' }}</dd>
                                <dt>{{ __('crm.offer_ui.history.browser') }}</dt><dd class="break-all">{{ $meta['user_agent'] ?? '—' }}</dd>
                            </dl>
                        </div>
                    @endif
                @elseif ($byCustomer)
                    <div class="mt-0.5 text-ink-soft">{{ __('crm.offer_ui.history.order_from_customer') }}@if (! empty($meta['customer_name'])) · {{ $meta['customer_name'] }}@endif</div>
                @else
                    <div class="mt-0.5 text-ink-soft">{{ $entry->user?->name ?? __('crm.documents.system') }}</div>
                @endif
                @if (! empty($meta['recipient_name']))
                    <div class="mt-0.5 break-words">{{ __('crm.offer_ui.history.sent_to', ['name' => $meta['recipient_name'].(! empty($meta['recipient_role']) ? ' ('.__('crm.contact_roles.'.$meta['recipient_role']).')' : '')]) }}</div>
                @endif
                {{-- Orders (user, 2026-10-21): the contract issued or reused, reservations, and the manual 1C cancel. --}}
                @if (! empty($meta['contract']))
                    <div class="mt-0.5 break-words" data-history-contract>{{ __(($meta['contract_issued'] ?? false) ? 'orders.history.contract_issued' : 'orders.history.contract_reused', ['number' => $meta['contract']]) }}</div>
                @endif
                @if (array_key_exists('reserved', $meta))
                    <div class="mt-0.5 break-words">{{ __('orders.history.accepted', ['reserved' => $meta['reserved'], 'short' => $meta['short'] ?? 0, 'warehouse' => $meta['warehouse'] ?? '—']) }}</div>
                @endif
                @if (array_key_exists('consumed', $meta))
                    <div class="mt-0.5 break-words">{{ trans_choice('orders.history.consumed', (int) $meta['consumed'], ['count' => (int) $meta['consumed']]) }}</div>
                @endif
                @if (array_key_exists('released', $meta) && (int) $meta['released'] > 0)
                    <div class="mt-0.5 break-words">{{ trans_choice('orders.history.released', (int) $meta['released'], ['count' => (int) $meta['released']]) }}</div>
                @endif
                @if (! empty($meta['cancel_in_1c']))
                    <div class="mt-1 rounded-lg bg-warn-bg px-2 py-1 font-semibold break-words text-warn-fg" data-history-cancel-in-1c>{{ __('orders.history.cancel_in_1c', ['number' => $meta['external_1c_number'] ?? '—']) }}</div>
                @endif
                @if ($isCreatedFrom)
                    <div class="mt-1 break-words">
                        @if ($createdFrom['url'])
                            {!! __('crm.documents.created_from_offer', ['number' => '<a href="'.e($createdFrom['url']).'" class="font-mono font-semibold text-primary hover:underline">'.e($createdFrom['number']).'</a>']) !!}
                        @else
                            {!! __('crm.documents.created_from_offer', ['number' => '<span class="font-mono font-semibold">'.e($createdFrom['number']).'</span>']) !!}
                        @endif
                    </div>
                @elseif (filled($entry->comment))
                    <div class="mt-1 break-words">{{ $entry->comment }}</div>
                @endif
            </div>
        </li>
    @endforeach
</ol>
