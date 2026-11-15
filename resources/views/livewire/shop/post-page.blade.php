{{-- A news item, article or client case (S6 pass 2; mockup "article"): crumbs, type · date · reading time, title,
     summary, cover, the CRM's sanitized text, case details. --}}
@php($isCase = $post->type === \App\Enums\PostType::Case)
<div>
    <section class="section on-bg" aria-labelledby="shop-post-title">
        <div class="wrap">
            <nav class="crumbs" aria-label="{{ __('shop.category.breadcrumbs') }}">
                <a href="{{ route('shop.home') }}">{{ __('shop.home_crumb') }}</a>
                <span aria-hidden="true">/</span><a href="{{ route($listRoute) }}">{{ __($isCase ? 'site.cases.title' : 'site.news.title') }}</a>
                <span aria-hidden="true">/</span><span aria-current="page">{{ $text->title }}</span>
            </nav>
            <article class="article" data-shop-article>
                <p class="caption my-2">
                    {{ __("site.types.{$post->type->value}") }} ·
                    <time datetime="{{ $post->published_at?->toIso8601String() }}">{{ $post->published_at?->translatedFormat('j F Y') }}</time> ·
                    {{ trans_choice('site.minutes', $minutes, ['count' => $minutes]) }}
                </p>
                <h1 id="shop-post-title" tabindex="-1">{{ $text->title }}</h1>
                @if ($isCase && ($post->client_name || $post->industry))
                    <p class="case-tag" data-shop-case-meta>
                        {{ $post->client_name }}@if ($post->client_name && $post->industry) · @endif{{ $post->industry ? __("site.industries.{$post->industry->value}") : '' }}
                    </p>
                @endif
                @if (filled($text->summary))
                    <p class="article-lead">{{ $text->summary }}</p>
                @endif
                @if ($post->coverUrl())
                    <img class="article-cover" src="{{ $post->coverUrl() }}" alt="" decoding="async">
                @endif
                <div class="article-body">{!! $text->body !!}</div>
            </article>
        </div>
    </section>
</div>
