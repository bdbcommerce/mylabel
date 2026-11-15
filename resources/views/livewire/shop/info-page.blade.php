{{-- A fixed information page (S6 pass 2): About, Delivery, Contacts, Warranty and service, Privacy. Contacts shows
     the Company details (phone, address, hours) above the text, so they are never typed twice. --}}
@inject('storefront', 'App\Services\Shop\Storefront')
<div>
    <section class="section on-bg" aria-labelledby="shop-page-title">
        <div class="wrap">
            <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
                <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
                <span aria-hidden="true">/</span><span aria-current="page">{{ $text->title }}</span>
            </nav>
            <article class="article" data-shop-page="{{ $page->key }}">
                <h1 id="shop-page-title" tabindex="-1">{{ $text->title }}</h1>
                @if ($isContacts)
                    @php($company = $storefront->company())
                    <div class="note-box mb-6" data-shop-contacts>
                        <x-shop.icon name="pin" />
                        <div>
                            <p class="m-0"><a class="tel" href="tel:+{{ $storefront->phoneDigits() }}">{{ $storefront->phoneDisplay() }}</a></p>
                            <p class="m-0">{{ __('shop.hours') }}</p>
                            @if ($company->get('address'))<p class="m-0">{{ $company->get('address') }}</p>@endif
                            @if ($company->get('email'))<p class="m-0"><a class="link" href="mailto:{{ $company->get('email') }}">{{ $company->get('email') }}</a></p>@endif
                        </div>
                    </div>
                @endif
                <div class="article-body">{!! $text->body !!}</div>
            </article>
        </div>
    </section>
</div>
