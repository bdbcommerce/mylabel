@extends('offer-public.layout')

{{-- One-time screen right after the client's own acceptance (session flash). No prices. --}}
@php($phone = \App\Services\Settings\CompanyDetails::formatPhone($managerPhone))
@php($acceptedAt = $offer->statusHistory->last(fn ($entry) => $entry->event === null && $entry->to_status === 'accepted')?->created_at ?? now())

@section('content')
    @include('offer-public.letterhead')
    <main class="notice">
        <div class="card" data-state="success" role="status">
            <div class="ic" style="background: #dcfce7"><svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#16A34A" stroke-width="3" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg></div>
            <h1>{{ __('offer_document.success.title', ['number' => $offer->number]) }}</h1>
            <p>{{ __('offer_document.success.body', ['name' => $acceptedName ?? '', 'date' => \App\Services\Documents\OfferDocument::date($acceptedAt), 'time' => $acceptedAt->format('H:i')]) }}</p>
            @if ($managerName || $phone)
                <div class="mgr">{{ __('offer_document.success.manager') }}@if ($managerName)<b>{{ $managerName }}</b>@endif{{ $phone }}</div>
            @endif
            @if ($phone)
                <a class="btn solid" href="tel:+{{ $managerPhone }}">{{ __('offer_document.page_ui.call') }}</a>
            @endif
        </div>
    </main>
@endsection
