{{-- The registration's case: New company, or Joins: company name; a website request (S4) says so. $registration. --}}
@if ($registration->joined_existing_company)
    <span data-case="join">{{ __('crm.registrations.case.join', ['company' => $registration->company?->displayName() ?? $registration->tax_id]) }}</span>
@else
    <span data-case="new">{{ __('crm.registrations.case.new') }}</span>
@endif
@if ($registration->isFromWebsite())
    <span class="text-ink-soft" data-case-source="website">· {{ $registration->source->label() }}</span>
@endif
