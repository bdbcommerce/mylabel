@extends('offer-public.layout')

{{-- The one 404 for every customer link that doesn't open (unknown, malformed, off, regenerated, draft, archived, deleted). Generic tags only. --}}
@php($pageTitle = __('offer_document.not_found.title'))

@section('content')
    <main class="notice">
        <div class="card">
            <div class="ic" style="background: #f1f5f9"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#475569" stroke-width="2.4" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg></div>
            <h1>{{ __('offer_document.not_found.title') }}</h1>
            <p>{{ __('offer_document.not_found.body') }}</p>
            <p class="muted">{{ $og['site_name'] }}</p>
        </div>
    </main>
@endsection
