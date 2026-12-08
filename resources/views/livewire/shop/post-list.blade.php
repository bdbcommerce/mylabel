{{-- News + articles (/news, tabs via ?type=) or client cases (/cases, industry chips via ?industry=); S6 pass 2. --}}
<div>
    <section class="section on-bg" aria-labelledby="shop-posts-title">
        <div class="wrap">
            <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
                <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
                <span aria-hidden="true">/</span><span aria-current="page">{{ $title }}</span>
            </nav>
            <div class="page-head">
                <h1 id="shop-posts-title" tabindex="-1">{{ $title }}</h1>
                <p class="muted">{{ __("site.{$segment}.lead") }}</p>
            </div>

            @if ($segment === 'news')
                <div class="chips chips-scroll mb-4" role="group" aria-label="{{ __('site.news.filter') }}" data-shop-post-filter>
                    @foreach (['' => __('site.news.all'), 'news' => __('site.types_plural.news'), 'article' => __('site.types_plural.article')] as $value => $label)
                        <button type="button" class="tab" wire:click="filter('{{ $value }}')" aria-pressed="{{ $type === $value ? 'true' : 'false' }}" wire:key="f-{{ $value ?: 'all' }}">{{ $label }}</button>
                    @endforeach
                </div>
            @elseif ($industries->count() > 1)
                <div class="chips chips-scroll mb-4" role="group" aria-label="{{ __('site.cases.filter') }}" data-shop-post-filter>
                    <button type="button" class="tab" wire:click="filter('')" aria-pressed="{{ $industry === '' ? 'true' : 'false' }}">{{ __('site.cases.all') }}</button>
                    @foreach ($industries as $option)
                        <button type="button" class="tab" wire:click="filter('{{ $option->value }}')" aria-pressed="{{ $industry === $option->value ? 'true' : 'false' }}" wire:key="f-{{ $option->value }}">{{ __("site.industries.{$option->value}") }}</button>
                    @endforeach
                </div>
            @endif

            <p class="sr-only" role="status">{{ trans_choice('site.count', $total, ['count' => $total]) }}</p>

            @if ($items->isEmpty())
                <div class="empty" data-shop-posts-empty><x-shop.icon name="doc" /><p class="mt-2.5 mb-0">{{ __("site.{$segment}.empty") }}</p></div>
            @else
                <div class="{{ $segment === 'cases' ? 'case-grid' : 'news-grid' }}" data-shop-posts>
                    @foreach ($items as $post)
                        <x-shop.post-card :post="$post" heading-level="h2" wire:key="post-{{ $post->id }}" />
                    @endforeach
                </div>
                @if ($hasMore)
                    <div class="mt-6 text-center">
                        <button type="button" class="btn btn-secondary btn-sm" wire:click="more" wire:loading.attr="disabled" data-shop-posts-more>{{ __('site.more') }}</button>
                    </div>
                @endif
            @endif
        </div>
    </section>
</div>
