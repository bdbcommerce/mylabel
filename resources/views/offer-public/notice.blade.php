@extends('offer-public.layout')

{{-- Accepted, expired/overdue or closed (rejected, client inactive): only the date and the manager. No prices, no lines. --}}
@php($phone = \App\Services\Settings\CompanyDetails::formatPhone($managerPhone))
@php($body = match ($state) {
    'accepted' => __('offer_document.notice.accepted_body', ['number' => $offer->number, 'date' => '<b>'.e($stateDate).'</b>']),
    'expired' => __('offer_document.notice.expired_body', ['number' => $offer->number, 'date' => '<b>'.e($stateDate).'</b>']),
    default => $stateDate
        ? __('offer_document.notice.closed_body', ['number' => $offer->number, 'date' => '<b>'.e($stateDate).'</b>'])
        : __('offer_document.notice.closed_body_no_date', ['number' => $offer->number]),
})

@section('content')
    @include('offer-public.letterhead')
    <main class="notice">
        <div class="card" data-state="{{ $state }}">
            @if ($state === 'accepted')
                <div class="ic" style="background: #dcfce7"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#16A34A" stroke-width="3" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg></div>
                <h1>{{ __('offer_document.notice.accepted_title') }}</h1>
            @elseif ($state === 'expired')
                <div class="ic" style="background: #fef3c7"><svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#B45309" stroke-width="2.4" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></div>
                <h1>{{ __('offer_document.notice.expired_title') }}</h1>
            @else
                <div class="ic" style="background: #f1f5f9"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#475569" stroke-width="2.4" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg></div>
                <h1>{{ __('offer_document.notice.closed_title') }}</h1>
            @endif
            {{-- Only system values (offer number, escaped date) are interpolated into $body. --}}
            <p>{!! $body !!}</p>
            @if ($managerName || $phone)
                <div class="mgr">{{ __('offer_document.page_ui.manager') }}:@if ($managerName)<b>{{ $managerName }}</b>@endif{{ $phone }}</div>
            @endif
            @if ($phone)
                <a class="btn solid" href="tel:+{{ $managerPhone }}">{{ __('offer_document.page_ui.call') }}</a>
            @endif
        </div>
    </main>
@endsection
