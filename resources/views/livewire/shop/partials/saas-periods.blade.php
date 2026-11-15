{{-- SaaS calculator period choice (product page and home banner): one radio per period in a fieldset, the discount as
     a pill. Inside an Alpine shopSaasCalc scope; $months is the server's starting period. --}}
<fieldset class="sc-periods" data-saas-periods>
    <legend class="sc-label">{{ __('shop.saas.period') }}</legend>
    <div class="chips">
        @foreach ($periods as $period)
            <label class="chip sc-period">
                <input type="radio" class="sr-only" name="{{ $calcId }}-period" value="{{ $period['months'] }}" x-model.number="months" @checked($period['months'] === $months)>
                <span>{{ trans_choice('saas.period', $period['months'], ['count' => $period['months']]) }}</span>
                @if ($period['discount'] > 0)
                    <span class="pill pill-ok">−{{ $period['discount'] }}%</span>
                @endif
            </label>
        @endforeach
    </div>
    <p class="sc-hint">{{ __('shop.saas.period_note') }}</p>
</fieldset>
