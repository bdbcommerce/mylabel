{{-- After a consent text (S4/S5 forms, S6): " (Privacy policy)" linking the page, opened in a new tab so the form
     keeps its input. Nothing while the page is hidden in this language (no dead link). --}}
@inject('storefront', 'App\Services\Shop\Storefront')
@if ($href = $storefront->companyLink('privacy'))
    (<a class="link" href="{{ $href }}" target="_blank" rel="noopener" data-shop-privacy-link>{{ __('site.nav.privacy') }}<span class="sr-only"> {{ __('site.new_tab') }}</span></a>)
@endif
