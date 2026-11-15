{{--
    Banners (S6): "On the slider" (live + scheduled, slider order, max 5, places meter, move up/down) and "Off or
    ended". Cards below 56rem. New slide and moving only with website.manage; titles always open the form.
--}}
@php
    $moveButton = 'flex size-11 flex-none cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9';
@endphp
<div x-data="{
         move(id, direction) {
             $wire.move(id, direction).then(() => $nextTick(() => {
                 const same = document.querySelector(`[data-move='${id}:${direction}']:not([disabled])`);
                 (same ?? document.querySelector(`[data-move='${id}:${-direction}']`))?.focus();
             }));
         },
     }">
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.website') }} / {{ __('crm.nav.website-banners') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.website-banners') }}</h1>
            <p class="mt-1 text-sm text-ink-soft">{{ __('cms.banners.list.intro') }}</p>
        </div>
        @if ($canManage)
            <a href="{{ route('crm.website.banners.create') }}" data-action="new-slide"
               class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">
                + {{ __('cms.banners.list.new') }}
            </a>
        @endif
    </div>

    <p class="sr-only" role="status" aria-live="polite" data-moved-live>{{ $announcement }}</p>
    <p class="sr-only" role="status" data-notice-live>{{ $notice }}</p>
    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-notice>{{ $notice }}</div>
    @endif
    @unless ($canManage)
        <p class="mb-4 text-[13px] text-ink-soft" data-view-only>{{ __('cms.view_only') }}</p>
    @endunless

    @if ($onSlider->isEmpty() && $offOrEnded->isEmpty())
        <div class="rounded-[14px] border border-line bg-white">
            <x-crm.empty-state icon="image" :title="__('cms.banners.list.empty_title')" :hint="__('cms.banners.list.empty_hint')" data-empty="none" />
            @if ($canManage)
                <div class="-mt-6 pb-10 text-center">
                    <a href="{{ route('crm.website.banners.create') }}" class="inline-flex min-h-11 items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">+ {{ __('cms.banners.list.new') }}</a>
                </div>
            @endif
        </div>
    @else
        @foreach (['on' => $onSlider, 'off' => $offOrEnded] as $group => $slides)
            <section class="@container mb-4 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="slides-{{ $group }}" data-group="{{ $group }}">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3.5 sm:px-4.5">
                    <div>
                        <h2 id="slides-{{ $group }}" class="text-[15px] font-bold">{{ __("cms.banners.list.group_{$group}") }}</h2>
                        <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __("cms.banners.list.group_{$group}_hint") }}</p>
                    </div>
                    @if ($group === 'on')
                        <div class="flex items-center gap-2" data-places="{{ $placesUsed }}">
                            <span class="flex gap-0.5" aria-hidden="true">
                                @for ($place = 1; $place <= $maxPlaces; $place++)
                                    <span @class(['h-2.5 w-5 rounded-sm', 'bg-amber-500' => $placesUsed >= $maxPlaces && $place <= $placesUsed, 'bg-primary' => $placesUsed < $maxPlaces && $place <= $placesUsed, 'bg-muted-bg' => $place > $placesUsed])></span>
                                @endfor
                            </span>
                            <span @class(['text-[12.5px] font-semibold', 'text-warn-fg' => $placesUsed >= $maxPlaces, 'text-ink-soft' => $placesUsed < $maxPlaces])>
                                {{ $placesUsed >= $maxPlaces ? __('cms.banners.list.full', ['max' => $maxPlaces]) : __('cms.banners.list.places', ['used' => $placesUsed, 'max' => $maxPlaces]) }}
                            </span>
                        </div>
                    @endif
                </div>

                @if ($slides->isEmpty())
                    <p class="px-4 py-6 text-center text-sm text-ink-soft sm:px-4.5">{{ __("cms.banners.list.group_{$group}_empty") }}</p>
                @else
                    <ul class="divide-y divide-line">
                        @foreach ($slides as $slide)
                            @php($state = $slide->state())
                            @php($title = $slide->titleFor('uz'))
                            <li wire:key="slide-{{ $slide->id }}" class="flex items-start gap-3 px-3 py-3 sm:px-4.5" data-slide="{{ $slide->id }}">
                                @if ($group === 'on')
                                    <span class="w-6 flex-none pt-1 text-center text-sm font-bold text-ink-soft tabular-nums" aria-hidden="true">{{ $loop->iteration }}</span>
                                @endif
                                <span class="hidden w-28 flex-none overflow-hidden rounded-lg border border-line bg-muted-bg @md:block" style="aspect-ratio: 3/1">
                                    @if ($slide->desktopUrl())<img src="{{ $slide->desktopUrl() }}" alt="" class="size-full object-cover" loading="lazy">@endif
                                </span>
                                <div class="min-w-0 flex-1">
                                    <a href="{{ route('crm.website.banners.edit', $slide) }}" class="inline-flex min-h-11 items-center text-[15px] font-semibold break-words text-primary hover:underline sm:min-h-0 sm:text-sm">{{ $title }}</a>
                                    <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[12.5px] text-ink-soft">
                                        <x-crm.badge :tone="$state->tone()" data-state="{{ $state->value }}">{{ $state->label() }}</x-crm.badge>
                                        @if (! $slide->phone_image)
                                            <x-crm.badge tone="warn" data-no-phone-image>{{ __('cms.banners.list.no_phone_image') }}</x-crm.badge>
                                        @endif
                                        <span>{{ $slide->starts_on || $slide->ends_on
                                            ? __('cms.banners.list.dates', ['from' => $slide->starts_on?->translatedFormat('j M Y') ?? __('cms.banners.list.now'), 'to' => $slide->ends_on?->translatedFormat('j M Y') ?? __('cms.banners.list.no_end')])
                                            : __('cms.banners.list.no_dates') }}</span>
                                    </div>
                                    <x-crm.lang-chips class="mt-1.5" :states="collect(config('crm.locales'))->mapWithKeys(fn ($locale) => [$locale => $slide->languageState($locale)])->all()" />
                                </div>
                                @if ($group === 'on' && $canManage)
                                    <div class="flex flex-none flex-col gap-1 @md:flex-row">
                                        <button type="button" x-on:click="move({{ $slide->id }}, -1)" @disabled($loop->first) data-move="{{ $slide->id }}:-1" class="{{ $moveButton }}"
                                                aria-label="{{ __('cms.banners.list.move_up', ['title' => $title]) }}" title="{{ __('cms.banners.list.move_up', ['title' => $title]) }}">
                                            <x-crm.icon name="chevron-down" :size="16" class="rotate-180" />
                                        </button>
                                        <button type="button" x-on:click="move({{ $slide->id }}, 1)" @disabled($loop->last) data-move="{{ $slide->id }}:1" class="{{ $moveButton }}"
                                                aria-label="{{ __('cms.banners.list.move_down', ['title' => $title]) }}" title="{{ __('cms.banners.list.move_down', ['title' => $title]) }}">
                                            <x-crm.icon name="chevron-down" :size="16" />
                                        </button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    @endif
</div>
