{{--
    Language tabs of the Website forms (S6): role=tablist, ←/→ Home/End, aria-selected; the Alpine `tab` of the form
    root decides the visible panel ({idPrefix}-panel-{locale}). Each tab shows its completeness as text (Complete /
    Incomplete / Empty; phones: a dot + sr text) and a red dot + "has errors" when a field in it failed.
    $states: locale => complete | partial | missing | empty; $errorTabs: error key => locale.
--}}
@php($withErrors = array_unique(array_values($errorTabs)))
<div class="px-4 pt-3 sm:px-4.5"
     x-data="{
         moveTab(event, direction) {
             const tabs = [...this.$root.querySelectorAll('[role=tab]')];
             let index = tabs.indexOf(event.target) + direction;
             if (direction === 'first') { index = 0; } else if (direction === 'last') { index = tabs.length - 1; }
             const next = tabs[(index + tabs.length) % tabs.length];
             next.focus(); next.click();
         },
     }">
    <div class="flex flex-wrap gap-1.5" role="tablist" aria-label="{{ __('cms.languages_label') }}">
        @foreach (config('crm.locales') as $locale)
            @php($state = in_array($states[$locale] ?? 'empty', ['missing', 'empty'], true) ? 'empty' : $states[$locale])
            <button type="button" role="tab" id="{{ $idPrefix }}-tab-{{ $locale }}" aria-controls="{{ $idPrefix }}-panel-{{ $locale }}" lang="{{ $locale }}"
                    x-on:click="tab = '{{ $locale }}'" x-bind:aria-selected="(tab === '{{ $locale }}').toString()" x-bind:tabindex="tab === '{{ $locale }}' ? 0 : -1"
                    x-on:keydown.right.prevent="moveTab($event, 1)" x-on:keydown.left.prevent="moveTab($event, -1)"
                    x-on:keydown.home.prevent="moveTab($event, 'first')" x-on:keydown.end.prevent="moveTab($event, 'last')"
                    wire:key="{{ $idPrefix }}-tab-{{ $locale }}" data-tab="{{ $locale }}" data-state="{{ $state }}"
                    class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-t-lg border border-b-0 border-transparent px-3 text-sm font-semibold text-ink-soft hover:bg-muted-bg aria-selected:border-line aria-selected:bg-white aria-selected:text-ink sm:min-h-9">
                <span class="sm:hidden">{{ strtoupper($locale) }}</span>
                <span class="hidden sm:inline">{{ config("crm.locale_names.{$locale}") }}</span>
                @if ($locale === config('crm.default_locale'))<span class="text-bad-fg" aria-hidden="true">*</span>@endif
                <span @class(['size-2 rounded-full sm:hidden', 'bg-ok-fg' => $state === 'complete', 'bg-amber-500' => $state === 'partial', 'bg-slate-300' => $state === 'empty']) aria-hidden="true"></span>
                <span @class(['rounded-full px-1.5 text-[11px] font-bold max-sm:sr-only', 'bg-ok-bg text-ok-fg' => $state === 'complete', 'bg-warn-bg text-warn-fg' => $state === 'partial', 'bg-muted-bg text-muted-fg' => $state === 'empty'])>{{ __("cms.tab_states.{$state}") }}</span>
                @if (in_array($locale, $withErrors, true))
                    <span class="size-2 rounded-full bg-red-600" aria-hidden="true" data-tab-error="{{ $locale }}"></span><span class="sr-only">{{ __('cms.has_errors') }}</span>
                @endif
            </button>
        @endforeach
    </div>
</div>
