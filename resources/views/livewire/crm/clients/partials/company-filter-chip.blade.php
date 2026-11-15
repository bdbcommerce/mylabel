{{-- ?company= on the offers / orders lists (S8 Documents tab): "Client: Baraka Market ×". --}}
@if ($filterCompany = $this->companyFilter)
    <div class="flex w-full flex-wrap items-center gap-2 text-[13px]" data-company-filter="{{ $filterCompany->id }}">
        <x-crm.badge tone="info">{{ __('companies.documents.client_filter', ['name' => $filterCompany->displayName()]) }}</x-crm.badge>
        <button type="button" wire:click="$set('company', '')" class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary hover:underline sm:min-h-0" aria-label="{{ __('companies.documents.clear_client_filter') }}">×</button>
    </div>
@endif
