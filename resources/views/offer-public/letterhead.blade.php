{{-- Letterhead in the template's accent colour: legal name, TIN, contacts. --}}
<header class="lh">
    <div class="lh-row">
        <div class="lh-brand">
            @if ($logo)
                <img class="lh-logo" src="{{ $logo }}" alt="{{ $company->brandName() }}">
            @else
                <span class="lh-mark" aria-hidden="true">{{ mb_substr($company->brandName(), 0, 2) }}</span>
            @endif
            <span>
                <span class="lh-name">{{ $company->get('legal_name') ?? $company->brandName() }}</span>
                @if ($company->get('tax_id'))
                    <span class="lh-sub">{{ __('offer_document.tin') }} {{ $company->get('tax_id') }}</span>
                @endif
            </span>
        </div>
        <div class="lh-contact">
            @if ($company->get('phone'))
                <a href="tel:+{{ $company->phoneDigits() }}">{{ \App\Services\Settings\CompanyDetails::formatPhone($company->get('phone')) }}</a>
            @endif
            @if ($company->get('email'))
                <a href="mailto:{{ $company->get('email') }}">{{ $company->get('email') }}</a>
            @endif
            @if ($company->get('website'))
                <span>{{ $company->get('website') }}</span>
            @endif
        </div>
    </div>
</header>
