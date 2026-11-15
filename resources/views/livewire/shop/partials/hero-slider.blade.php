{{-- Home hero slider (S6 pass 2): live slides in the visitor's language, in slider order (BannerSlider::liveFor()).
     Desktop: the text in a solid dark panel on the left, the 3:1 picture on the right; phones: the 4:3 picture (the
     phone image, else the desktop one cropped from the centre) with the panel below. The text is never on the
     picture. Previous / next / dots / Pause; autoplay 7 s (pauses on hover and focus; none with reduced motion). --}}
@php($locale = app()->getLocale())
@php($count = $slides->count())
<section class="hero-slider" aria-roledescription="carousel" aria-label="{{ __('site.slider.label') }}" data-shop-hero-slider
         data-slide-of="{{ __('site.slider.slide_of', ['current' => ':current', 'count' => ':count']) }}"
         x-data="shopHeroSlider({{ $count }})" x-on:mouseenter="hover = true" x-on:mouseleave="hover = false"
         x-on:focusin="focus = true" x-on:focusout="focus = $root.contains($event.relatedTarget)">
    <h1 class="sr-only">{{ __('shop.home.title') }}</h1>
    <div class="hs-track">
        @foreach ($slides as $slide)
            @php($href = $slide->href($locale))
            <div class="hs-slide" role="group" aria-roledescription="slide" aria-label="{{ __('site.slider.slide_of', ['current' => $loop->iteration, 'count' => $count]) }}"
                 x-show="current === {{ $loop->index }}" x-bind:inert="current !== {{ $loop->index }}" @unless ($loop->first) x-cloak @endunless
                 wire:key="slide-{{ $slide->id }}" data-shop-slide="{{ $slide->id }}">
                <div class="hs-panel dark">
                    <h2 class="hs-title">{{ $slide->titleFor($locale) }}</h2>
                    @if ($slide->textFor($locale) !== '')<p class="hs-text">{{ $slide->textFor($locale) }}</p>@endif
                    @if ($href && $slide->buttonFor($locale) !== '')
                        <a class="btn btn-primary btn-lg" href="{{ $href }}" @if ($slide->opensInNewTab()) target="_blank" rel="noopener" @endif>{{ $slide->buttonFor($locale) }}</a>
                    @endif
                </div>
                <picture class="hs-media">
                    @if ($slide->phoneUrl())<source media="(max-width: 700px)" srcset="{{ $slide->phoneUrl() }}">@endif
                    <img src="{{ $slide->desktopUrl() }}" alt="" @if ($loop->first) fetchpriority="high" @else loading="lazy" @endif decoding="async">
                </picture>
            </div>
        @endforeach
    </div>
    @if ($count > 1)
        <div class="hs-controls wrap">
            <button type="button" class="icon-btn" x-on:click="go(current - 1)" aria-label="{{ __('site.slider.previous') }}"><x-shop.icon name="left" /></button>
            <div class="hs-dots">
                @foreach ($slides as $slide)
                    <button type="button" class="hs-dot" x-on:click="go({{ $loop->index }})" x-bind:aria-current="current === {{ $loop->index }} ? 'true' : 'false'"
                            aria-label="{{ __('site.slider.go_to', ['number' => $loop->iteration]) }}" wire:key="dot-{{ $slide->id }}"></button>
                @endforeach
            </div>
            <button type="button" class="icon-btn" x-on:click="go(current + 1)" aria-label="{{ __('site.slider.next') }}"><x-shop.icon name="right" /></button>
            <button type="button" class="btn btn-ghost hs-pause" x-on:click="toggle()" data-shop-slider-pause>
                <span x-show="playing">{{ __('site.slider.pause') }}</span><span x-show="! playing" x-cloak>{{ __('site.slider.play') }}</span>
            </button>
        </div>
        <p class="sr-only" aria-live="polite" x-text="announcement"></p>
    @endif
</section>
