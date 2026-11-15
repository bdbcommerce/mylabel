{{--
    Appearance (S6): shop theme picker (radio group of 3 cards drawn with each theme's tokens; the drawing is
    aria-hidden), Apply theme… (x-crm.confirm-modal, website.manage), Preview on the shop (/?theme_preview=, staff
    only), then the read-only home product tabs status.
--}}
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.website') }} / {{ __('crm.nav.website-appearance') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.website-appearance') }}</h1>
    </div>

    <p class="sr-only" role="status" data-notice-live>{{ $notice }}</p>
    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-notice>{{ $notice }}</div>
    @endif
    @unless ($canManage)
        <p class="mb-4 text-[13px] text-ink-soft" data-view-only>{{ __('cms.view_only') }}</p>
    @endunless

    <section class="mb-4 overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="theme-title">
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
            <h2 id="theme-title" class="text-[15px] font-bold">{{ __('cms.appearance.theme_title') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('cms.appearance.theme_hint') }}</p>
        </div>
        <div class="flex flex-col gap-4 px-4 py-4 sm:px-4.5">
            <div class="grid gap-3 sm:grid-cols-3" role="radiogroup" aria-labelledby="theme-title">
                @foreach ($themes as $themeKey)
                    @php($t = $tokens[$themeKey] ?? $tokens['mylabel'])
                    <label wire:key="theme-{{ $themeKey }}" data-theme-card="{{ $themeKey }}"
                           class="flex cursor-pointer flex-col overflow-hidden rounded-[12px] border-2 border-line has-[:checked]:border-primary has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-primary">
                        <input type="radio" wire:model.live="theme" value="{{ $themeKey }}" class="sr-only" @disabled(! $canManage) aria-describedby="theme-{{ $themeKey }}-desc">
                        <div class="flex flex-col gap-1.5 p-2.5" style="background: {{ $t['bg'] }}" aria-hidden="true">
                            <div class="flex items-center gap-1.5 rounded px-2 py-1" style="background: {{ $t['surface'] }}; border: 1px solid {{ $t['border'] }}">
                                <span class="size-2.5 rounded-sm" style="background: {{ $t['accent'] }}"></span>
                                <span class="h-1.5 w-10 rounded" style="background: {{ $t['text'] }}"></span>
                            </div>
                            <div class="flex flex-col gap-1 rounded px-2 py-2" style="background: {{ $t['dark'] }}">
                                <span class="h-1.5 w-16 rounded" style="background: {{ $t['on_dark'] }}"></span>
                                <span class="h-1 w-12 rounded" style="background: {{ $t['on_dark_2'] }}"></span>
                                <span class="mt-0.5 rounded px-1.5 py-0.5 text-[9px] font-bold w-fit" style="background: {{ $t['accent'] }}; color: {{ $t['on_accent'] }}">Aa</span>
                            </div>
                            <div class="grid grid-cols-2 gap-1.5">
                                @foreach ([0, 1] as $card)
                                    <div class="flex flex-col gap-1 rounded p-1.5" style="background: {{ $t['surface'] }}; border: 1px solid {{ $t['border'] }}">
                                        <span class="h-6 rounded" style="background: {{ $t['ph'] }}"></span>
                                        @if ($card === 0)<span class="w-fit rounded px-1 text-[8px] font-bold" style="background: {{ $t['badge_bg'] }}; color: {{ $t['badge_fg'] }}">NEW</span>@endif
                                        <span class="h-1.5 w-10 rounded" style="background: {{ $t['text'] }}"></span>
                                        <span class="h-1 w-8 rounded" style="background: {{ $t['link'] }}"></span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="flex flex-col gap-0.5 border-t border-line bg-white px-3 py-2.5">
                            <span class="flex items-center gap-2 text-sm font-bold">
                                {{ __("cms.appearance.themes.{$themeKey}.name") }}
                                @if ($current === $themeKey)<x-crm.badge tone="ok" data-current-theme>{{ __('cms.appearance.current') }}</x-crm.badge>@endif
                            </span>
                            <span id="theme-{{ $themeKey }}-desc" class="text-[12.5px] text-ink-soft">{{ __("cms.appearance.themes.{$themeKey}.description") }}</span>
                        </div>
                    </label>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                @if ($canManage)
                    @php($pickedName = __("cms.appearance.themes.{$theme}.name"))
                    <button type="button" data-action="apply-theme" @disabled($theme === $current) aria-describedby="theme-apply-hint"
                            x-on:click="$store.confirm.ask({ title: {{ $js(__('cms.appearance.confirm_title', ['theme' => $pickedName])) }}, body: {{ $js(__('cms.appearance.confirm_body')) }}, confirm: {{ $js(__('cms.appearance.apply')) }}, busy: {{ $js(__('cms.appearance.applying')) }}, action: () => $wire.applyTheme() })"
                            class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-default disabled:opacity-50 sm:min-h-9 sm:text-[13px]">
                        <x-crm.icon name="palette" :size="15" /> {{ __('cms.appearance.apply') }}…
                    </button>
                @endif
                <a href="{{ url('/').'?theme_preview='.$theme }}" target="_blank" rel="noopener" data-action="preview-theme"
                   class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                    <x-crm.icon name="eye" :size="15" /> {{ __('cms.appearance.preview') }}
                </a>
                <span id="theme-apply-hint" class="text-[12.5px] text-ink-soft">
                    {{ $theme === $current ? __('cms.appearance.already', ['theme' => __("cms.appearance.themes.{$current}.name")]) : __('cms.appearance.switches', ['from' => __("cms.appearance.themes.{$current}.name"), 'to' => __("cms.appearance.themes.{$theme}.name")]) }}
                </span>
            </div>
        </div>
    </section>

    <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="tabs-title" data-badge-tabs>
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5">
            <h2 id="tabs-title" class="text-[15px] font-bold">{{ __('cms.appearance.tabs_title') }}</h2>
            <p class="mt-0.5 text-[12.5px] text-ink-soft">{{ __('cms.appearance.tabs_hint', ['max' => \App\Services\Website\HomeBadgeTabs::MAX_PRODUCTS]) }}</p>
        </div>
        @if (collect($badgeTabs)->sum('count') === 0)
            <x-crm.empty-state icon="products" :title="__('cms.appearance.tabs_empty')" :hint="__('cms.appearance.tabs_empty_hint')" data-empty="tabs" />
        @else
            <table class="w-full border-collapse text-[13px]">
                <thead>
                    <tr>
                        @foreach (['tab', 'products', 'home'] as $column)
                            <th class="border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase sm:px-4.5">{{ __("cms.appearance.columns.{$column}") }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($badgeTabs as $row)
                        <tr class="border-b border-line last:border-b-0" data-badge-tab="{{ $row['badge']->value }}">
                            <td class="px-3 py-2.5 font-semibold sm:px-4.5">{{ __("cms.appearance.badges.{$row['badge']->value}") }}</td>
                            <td class="px-3 py-2.5 tabular-nums sm:px-4.5">{{ $row['count'] }}</td>
                            <td class="px-3 py-2.5 sm:px-4.5">
                                @if ($row['shown'] === 0)
                                    <x-crm.badge tone="muted">{{ __('cms.appearance.tab_hidden') }}</x-crm.badge>
                                @else
                                    {{ trans_choice('cms.appearance.shows', $row['shown'], ['count' => $row['shown']]) }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</div>
