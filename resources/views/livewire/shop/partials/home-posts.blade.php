{{-- Home client cases and news / articles blocks (S6 pass 2): the 3 newest of each, each block hidden when empty. The
     news block has News / Articles tabs (no Video: user, 2026-11-04). --}}
@if ($cases->isNotEmpty())
    <section class="section on-bg" aria-labelledby="shop-home-cases" data-shop-home-cases>
        <div class="wrap">
            <div class="sec-head"><h2 id="shop-home-cases">{{ __('site.cases.home_title') }}</h2><a class="link-ui" href="{{ route('shop.cases') }}">{{ __('site.cases.all_link') }}</a></div>
            <div class="case-grid">
                @foreach ($cases as $post)
                    <x-shop.post-card :post="$post" wire:key="home-case-{{ $post->id }}" />
                @endforeach
            </div>
        </div>
    </section>
@endif

@if ($news !== [])
    @php($firstKind = array_key_first($news))
    <section class="section on-bg" aria-labelledby="shop-home-news-posts" data-shop-home-news x-data="{ kind: @js($firstKind) }">
        <div class="wrap">
            <div class="sec-head"><h2 id="shop-home-news-posts">{{ __('site.news.home_title') }}</h2><a class="link-ui" href="{{ route('shop.news') }}">{{ __('site.news.all_link') }}</a></div>
            @if (count($news) > 1)
                <div class="tabs" role="tablist" aria-labelledby="shop-home-news-posts">
                    @foreach ($news as $kind => $items)
                        <button type="button" class="tab" role="tab" id="news-tab-{{ $kind }}" aria-controls="news-panel-{{ $kind }}"
                                x-bind:aria-selected="(kind === '{{ $kind }}').toString()" aria-selected="{{ $kind === $firstKind ? 'true' : 'false' }}"
                                x-bind:tabindex="kind === '{{ $kind }}' ? 0 : -1" x-on:click="kind = '{{ $kind }}'"
                                x-on:keydown.right.prevent="kind = kind === 'news' ? 'article' : 'news'; $nextTick(() => document.getElementById('news-tab-' + kind)?.focus())"
                                x-on:keydown.left.prevent="kind = kind === 'news' ? 'article' : 'news'; $nextTick(() => document.getElementById('news-tab-' + kind)?.focus())"
                                wire:key="news-tab-{{ $kind }}">{{ __("site.types_plural.{$kind}") }}</button>
                    @endforeach
                </div>
            @endif
            @foreach ($news as $kind => $items)
                <div id="news-panel-{{ $kind }}" @if (count($news) > 1) role="tabpanel" aria-labelledby="news-tab-{{ $kind }}" @endif class="news-grid mt-3.5"
                     x-show="kind === '{{ $kind }}'" @unless ($kind === $firstKind) x-cloak @endunless wire:key="news-panel-{{ $kind }}">
                    @foreach ($items as $post)
                        <x-shop.post-card :post="$post" wire:key="home-news-{{ $post->id }}" />
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>
@endif
