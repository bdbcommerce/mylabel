{{--
    A ticket's status badge (label per type), billing tag and flags (spec §0.1). $overdue: the client has an overdue
    invoice (computed once per list page). $short: the short card label for awaiting_parts (C26).
--}}
@php($viewer = auth()->user())
<x-crm.badge :tone="$ticket->status->tone()" data-ticket-status="{{ $ticket->status->value }}">{{ \App\Services\ServiceTickets\TicketView::statusLabel($ticket, $short ?? false) }}</x-crm.badge>
<x-crm.billing-tag :billing="$ticket->billing" />
@foreach (\App\Services\ServiceTickets\TicketView::flags($ticket, $viewer, $overdue ?? false) as [$flagLabel, $flagTone])
    <x-crm.badge :tone="$flagTone" data-ticket-flag>{{ $flagLabel }}</x-crm.badge>
@endforeach
