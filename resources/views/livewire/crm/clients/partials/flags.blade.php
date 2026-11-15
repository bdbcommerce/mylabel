{{-- Exception flags only (spec screen 1): Blocked, Waiting for approval, Archived, Waiting for 1C, Also supplier/client. --}}
@if ($company->trashed())
    <x-crm.badge tone="muted" data-flag="archived">{{ __('companies.flags.archived') }}</x-crm.badge>
@endif
@if ($company->registration_status === \App\Enums\RegistrationStatus::Pending)
    <x-crm.badge tone="warn" data-flag="pending">{{ __('companies.flags.pending') }}</x-crm.badge>
@endif
@if ($company->status === \App\Enums\CompanyStatus::Blocked)
    <x-crm.badge tone="bad" data-flag="blocked">{{ __('companies.flags.blocked') }}</x-crm.badge>
@endif
@if ($company->isRegistrationApproved() && ! $company->isLinkedToOneC() && ! $company->is_foreign)
    <x-crm.badge tone="info" data-flag="waiting-1c">{{ __('companies.flags.waiting_1c') }}</x-crm.badge>
@endif
@if ($company->is_foreign)
    <x-crm.badge tone="muted" data-flag="foreign">{{ __('companies.flags.foreign') }}</x-crm.badge>
@endif
@if (($suppliers ?? false) ? $company->is_client : $company->is_supplier)
    <x-crm.badge tone="muted">{{ ($suppliers ?? false) ? __('companies.flags.also_client') : __('companies.flags.also_supplier') }}</x-crm.badge>
@endif
