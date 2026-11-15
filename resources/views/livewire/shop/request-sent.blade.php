{{-- Request sent, step 3 of 3 (App\Livewire\Shop\RequestSent; mockup section 8b): the real offer number, estimate, line
     count and what happens next. Deliberately no customer link and no "Track in Telegram" button (S4 decisions). --}}
@use('App\Services\Shop\SaasShowcase')
<div class="wrap pb-12 q-sent" data-shop-sent-page>
    <div class="pt-4">
        @include('livewire.shop.partials.quote-stepper', ['step' => 3])
    </div>

    @if ($result !== [])
        <div class="form-card">
            <div class="success-box">
                <div class="tick"><x-shop.icon name="check" /></div>
                <h1 id="shop-sent-title" tabindex="-1" x-data x-init="$el.focus()">{{ __('shop.sent_page.title') }}</h1>
                <p class="q-sent-no">{{ __('shop.sent_page.number') }} <strong data-shop-sent-number>{{ $result['offer_number'] }}</strong>.
                    {{ __('shop.sent_page.number_note') }}</p>
            </div>

            @if (($result['dropped'] ?? []) !== [])
                <div class="notice notice-warn" data-shop-sent-dropped>
                    <x-shop.icon name="info" />
                    <p>{{ __('shop.sent_page.dropped', ['names' => implode(', ', $result['dropped'])]) }}</p>
                </div>
            @endif

            <h2 class="mt-3">{{ __('shop.sent_page.next') }}</h2>
            <ol class="timeline">
                @foreach (['check', 'offer', 'accept'] as $index => $step)
                    <li>
                        <span class="n" aria-hidden="true">{{ $index + 1 }}</span>
                        <div><h3>{{ __("shop.sent_page.steps.{$step}.title") }}</h3><p>{{ __("shop.sent_page.steps.{$step}.text") }}</p></div>
                    </li>
                @endforeach
            </ol>

            <div class="sum-row q-sent-row"><span>{{ __('shop.sent_page.lines') }}</span><strong data-shop-sent-lines>{{ trans_choice('shop.quote_page.lines_count', $result['line_count'], ['count' => $result['line_count']]) }}</strong></div>
            @if (($result['price_needed_count'] ?? 0) > 0)
                <div class="sum-row"><span>{{ __('shop.quote_page.price_needed') }}</span><strong data-shop-sent-price-needed>{{ trans_choice('shop.quote_page.lines_count', $result['price_needed_count'], ['count' => $result['price_needed_count']]) }}</strong></div>
            @endif
            <div class="sum-row"><span>{{ __('shop.quote_page.total') }} <span class="est-tag">{{ __('shop.quote_page.estimate_tag') }}</span></span><strong data-shop-sent-total>{{ SaasShowcase::money($result['total']) }}</strong></div>
            <p class="caption mt-2 mb-0">{{ ($result['price_needed_count'] ?? 0) > 0 ? __('shop.sent_page.total_note_price_needed') : __('shop.sent_page.total_note') }}</p>

            <div class="mt-5 flex flex-wrap gap-2.5">
                <a class="btn btn-primary" href="{{ route('shop.home') }}">{{ __('shop.sent_page.home') }}</a>
            </div>
        </div>
    @endif
</div>
