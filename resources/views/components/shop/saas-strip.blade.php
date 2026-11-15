@props(['product', 'price' => null])
{{-- SaaS category strip (S3, user 2026-10-31; mockup 13a "cta-strip"): on the SaaS category and its sub-categories,
     a short invitation to the calculator of $product (SaasShowcase::stripTarget()) with its "from" price. --}}
<section class="saas-strip" aria-labelledby="saas-strip-title" data-shop-saas-strip>
    <span class="ic-wrap"><x-shop.icon name="calc" /></span>
    <div class="saas-strip-text">
        <h2 id="saas-strip-title">{{ __('shop.saas.strip_title') }}</h2>
        <p>{{ __('shop.saas.strip_text') }}</p>
        @if ($price !== null)
            <p class="saas-strip-from">{{ __('shop.saas.strip_from', [
                'price' => __('shop.price.from', ['amount' => \App\Services\Shop\SaasShowcase::number($price)]).__('shop.price.per_month'),
            ]) }}</p>
        @endif
    </div>
    <a class="btn btn-primary" href="{{ route('shop.product', $product) }}#shop-sec-calc" data-saas-strip-link>
        <x-shop.icon name="calc" />{{ __('shop.saas.strip_cta') }}
    </a>
</section>
