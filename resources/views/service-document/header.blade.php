<div class="head">
    <div>
        @if ($logo)<img src="{{ $logo }}" alt="" style="max-height:26px;max-width:110px"><br>@endif
        <strong>{{ $company->get('legal_name') ?? $company->brandName() }}</strong><br>
        @if ($company->get('tax_id'))<span class="muted">{{ __('deliveries.note.stir') }} {{ $company->get('tax_id') }}</span><br>@endif
        @if ($company->get('address'))<span class="muted">{{ $company->get('address') }}</span><br>@endif
        @if ($company->get('phone'))<span class="muted">{{ \App\Services\Settings\CompanyDetails::formatPhone($company->get('phone')) ?? $company->get('phone') }}</span>@endif
    </div>
    <div class="right">
        <h1>{{ $title }} № {{ $ticket->number }}</h1>
        <span class="muted">{{ __('deliveries.note.date') }}: {{ $date }}</span>
        @isset($copy)<div class="copy">{{ $copy }}</div>@endisset
    </div>
</div>
