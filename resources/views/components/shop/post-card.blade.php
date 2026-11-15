@props(['post', 'headingLevel' => 'h3'])
{{-- A news / article card or a client case card (S6 pass 2; mockup news() and caseCard()). The cover, else a type
     placeholder; the summary, else the start of the text. $post has the visitor language's translation loaded. --}}
@php
    $locale = app()->getLocale();
    $text = $post->translation($locale);
    $isCase = $post->type === \App\Enums\PostType::Case;
    $url = route($isCase ? 'shop.cases.show' : 'shop.news.show', $post->slug);
@endphp
@if ($isCase)
    <article {{ $attributes->class('case') }} data-shop-post="{{ $post->id }}">
        @if ($post->coverUrl())
            <img class="case-cover" src="{{ $post->coverUrl() }}" alt="" loading="lazy" decoding="async">
        @else
            <div class="ph" aria-hidden="true"><x-shop.icon name="briefcase" /></div>
        @endif
        <div class="case-body">
            @if ($post->industry)<span class="case-tag">{{ __("site.industries.{$post->industry->value}") }}</span>@endif
            <{{ $headingLevel }} class="case-title"><a href="{{ $url }}">{{ ($post->client_name ? $post->client_name.' — ' : '').$text->title }}</a></{{ $headingLevel }}>
            <p class="muted m-0">{{ $text->cardSummary(180) }}</p>
        </div>
    </article>
@else
    <a {{ $attributes->class('news') }} href="{{ $url }}" data-shop-post="{{ $post->id }}">
        @if ($post->coverUrl())
            <img class="news-cover" src="{{ $post->coverUrl() }}" alt="" loading="lazy" decoding="async">
        @else
            <div class="ph" aria-hidden="true"><x-shop.icon name="doc" /></div>
        @endif
        <div class="news-body">
            <div class="meta"><span class="kind">{{ __("site.types.{$post->type->value}") }}</span><span>{{ $post->published_at?->translatedFormat('j F Y') }}</span></div>
            <{{ $headingLevel }}>{{ $text->title }}</{{ $headingLevel }}>
            <p class="muted m-0">{{ $text->cardSummary(140) }}</p>
            <span class="more">{{ __('site.read') }}</span>
        </div>
    </a>
@endif
