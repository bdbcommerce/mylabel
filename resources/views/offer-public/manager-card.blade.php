{{-- The offer's current manager: name, work phone (else the company phone), email. --}}
@php($phone = \App\Services\Settings\CompanyDetails::formatPhone($managerPhone))
@if ($managerName || $phone)
    <div class="card">
        <div class="lbl">{{ __('offer_document.page_ui.manager') }}</div>
        @if ($managerName)<div class="mgr-name">{{ $managerName }}</div>@endif
        @if ($phone)<a class="mgr-line" href="tel:+{{ $managerPhone }}">{{ $phone }}</a>@endif
        @if ($managerEmail)<a class="mgr-line" href="mailto:{{ $managerEmail }}">{{ $managerEmail }}</a>@endif
        @if ($phone)<a class="btn full" style="margin-top: 12px" href="tel:+{{ $managerPhone }}">{{ __('offer_document.page_ui.call') }}</a>@endif
    </div>
@endif
