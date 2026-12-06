@props(['storefront'])
{{-- Shop footer (mockup): about + phone + CTAs ("Get a quote" / "Request a call" open the form modals, S5),
     Company / Partners ("Become a dealer" → Mini App, the Telegram channel when configured) / Catalog (from the CRM
     categories) / Service (service page, custom labels) columns, legal line from Settings → Company details (+ the privacy policy when visible). Company links (S6): news, cases and the published pages. Pages not
     built yet are placeholder links (no href). --}}
@php($company = $storefront->company())
<footer class="footer">
    <div class="wrap">
        <div class="foot-grid">
            <div>
                <a class="logo" href="{{ route('shop.home') }}" aria-label="{{ __('shop.home_link') }}"><span class="logo-mark" aria-hidden="true"></span><span class="logo-word">MyLabel</span></a>
                <p class="my-2.5 text-on-dark-2">{{ __('shop.footer.about') }}</p>
                <a class="tel" href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a>
                <p class="mb-3 text-sm text-on-dark-2">{{ __('shop.hours') }}</p>
                <div class="flex flex-wrap gap-2.5">
                    <button type="button" class="btn btn-primary" aria-haspopup="dialog" aria-controls="shop-offer-modal" data-shop-open="offer">{{ __('shop.cta.offer') }}</button>
                    <button type="button" class="btn btn-on-dark" aria-haspopup="dialog" aria-controls="shop-callback-modal" data-shop-open="callback">{{ __('shop.cta.call') }}</button>
                </div>
            </div>
            <div>
                <h2>{{ __('shop.footer.company') }}</h2>
                <ul>
                    @foreach (['about', 'cases', 'news', 'delivery', 'contacts', 'career'] as $item)
                        @if ($href = $storefront->companyLink($item))
                            <li><a href="{{ $href }}" data-shop-footer-link="{{ $item }}">{{ __("shop.nav.{$item}") }}</a></li>
                        @endif
                    @endforeach
                </ul>
            </div>
            <div>
                <h2>{{ __('shop.footer.partners') }}</h2>
                <ul>
                    <li><x-shop.dealer-link :label="__('shop.nav.dealer')" /></li>
                    <li><x-shop.dealer-link :label="__('shop.footer.integrators')" /></li>
                    @if ($storefront->telegramChannelUrl())
                        <li><a href="{{ $storefront->telegramChannelUrl() }}" target="_blank" rel="noopener" data-shop-telegram-channel>{{ __('forms.newsletter.footer_link') }}<span class="sr-only"> {{ __('forms.dealer.opens_telegram') }}</span></a></li>
                    @endif
                </ul>
            </div>
            <div>
                <h2>{{ __('shop.footer.catalog') }}</h2>
                <ul data-shop-footer-catalog>
                    @foreach ($storefront->catalogMenu() as $group)
                        <li><a href="{{ route('shop.category', $group['slug']) }}">{{ $group['name'] }}</a></li>
                    @endforeach
                </ul>
            </div>
            <div>
                <h2>{{ __('shop.footer.service') }}</h2>
                <ul>
                    <li><a href="{{ route('shop.service') }}#repair-form" data-shop-nav="service">{{ __('shop.footer.repair') }}</a></li>
                    <li><a href="{{ route('shop.service') }}">{{ __('shop.footer.setup') }}</a></li>
                    <li><a href="{{ route('shop.custom') }}" data-shop-nav="custom">{{ __('shop.footer.custom_labels') }}</a></li>
                    @if ($href = $storefront->companyLink('warranty'))
                        <li><a href="{{ $href }}" data-shop-footer-link="warranty">{{ __('site.nav.warranty') }}</a></li>
                    @endif
                </ul>
            </div>
        </div>
        <div class="foot-legal">
            <span>© {{ now()->year }} {{ $company->get('legal_name') ?? 'MyLabel' }}@if ($company->get('tax_id')) · {{ __('shop.footer.tax_id', ['tax_id' => $company->get('tax_id')]) }}@endif @if ($company->get('address')) · {{ $company->get('address') }}@endif</span>
            <span>{{ __('shop.footer.prices_note') }}@if ($href = $storefront->companyLink('privacy')) · <a href="{{ $href }}" data-shop-footer-link="privacy">{{ __('site.nav.privacy') }}</a>@endif</span>
        </div>
    </div>
</footer>
