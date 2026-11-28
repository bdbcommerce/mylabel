{{--
    CRM top-bar search (S9, spec .claude/crm/top-bar-search.html #spec). ARIA 1.2 combobox: the input keeps focus,
    the panel is a listbox of groups whose rows and "See all" links are options (real links, so Ctrl/⌘-click and
    middle-click open a new tab). ≥901px a field with a drop-down panel; below that a 44px icon opening a full-screen
    sheet (role=dialog). The field row is wire:ignore (Alpine owns its value); the panel body is rendered by the
    server for the last term sent and re-keyed on every render so window.crmGlobalSearch picks up the new options.
--}}
@php
    $optionIndex = 0;
    $groupIcons = ['offers' => 'offers', 'orders' => 'orders', 'companies' => 'customers', 'products' => 'products', 'price-agreements' => 'price-agreements', 'leads' => 'leads', 'tenders' => 'tenders'];
@endphp
<div x-data="crmGlobalSearch(@js([
         'min' => \App\Services\Search\SearchTerm::MIN_LENGTH,
         'max' => \App\Services\Search\CrmSearch::MAX_LENGTH,
         'moreChars' => [1 => trans_choice('crm.search.more_chars', 1, ['count' => 1]), 2 => trans_choice('crm.search.more_chars', 2, ['count' => 2])],
         'searching' => __('crm.search.searching'),
         'error' => __('crm.search.error'),
     ]))"
     x-on:keydown.window="shortcut($event)"
     x-on:popstate.window="onPopState()"
     class="flex min-w-0 items-center min-[901px]:max-w-[420px] min-[901px]:flex-1"
     data-crm-search>
    {{-- Phones: the search icon opens the sheet. --}}
    <button type="button" x-ref="trigger" x-on:click="openSheet()"
            class="flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg border border-line bg-white text-ink-soft min-[901px]:hidden"
            aria-haspopup="dialog" x-bind:aria-expanded="sheetOpen.toString()" aria-controls="crm-search-box" aria-label="{{ __('crm.search.label') }}" data-search-trigger>
        <x-crm.icon name="search" />
    </button>

    <div id="crm-search-box" x-ref="box"
         class="relative hidden min-[901px]:block min-[901px]:w-full"
         x-bind:class="sheetOpen && 'max-[900px]:fixed max-[900px]:inset-0 max-[900px]:z-50 max-[900px]:flex max-[900px]:flex-col max-[900px]:bg-white max-[900px]:pt-[env(safe-area-inset-top)] max-[900px]:pr-[env(safe-area-inset-right)] max-[900px]:pb-[env(safe-area-inset-bottom)] max-[900px]:pl-[env(safe-area-inset-left)]'"
         x-bind:role="sheetOpen && ! isDesktop ? 'dialog' : null"
         x-bind:aria-modal="sheetOpen && ! isDesktop ? 'true' : null"
         x-bind:aria-label="sheetOpen && ! isDesktop ? @js(__('crm.search.label')) : null"
         x-trap.noscroll.noautofocus="sheetOpen && ! isDesktop"
         x-on:focusout="onFocusOut($event)"
         x-on:click.outside="if (isDesktop) { open = false }"
         data-search-sheet>
        {{-- Field row: 44px / 16px on the phone sheet (with a Close text button), 38px / 13px in the desktop top bar. --}}
        <div wire:ignore class="flex flex-none items-center gap-2 max-[900px]:border-b max-[900px]:border-line max-[900px]:p-3">
            <div class="flex min-h-11 min-w-0 flex-1 items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary focus-within:bg-white focus-within:ring-2 focus-within:ring-primary/25 min-[901px]:min-h-[38px]">
                <x-crm.icon name="search" :size="15" />
                <input x-ref="input" type="text" inputmode="search" autocomplete="off" spellcheck="false"
                       maxlength="{{ \App\Services\Search\CrmSearch::MAX_LENGTH }}"
                       class="min-w-0 flex-1 border-none bg-transparent py-2 text-base text-ink outline-none placeholder:text-slate-500 min-[901px]:py-1.5 min-[901px]:text-[13px]"
                       placeholder="{{ __('crm.search.hint') }}"
                       role="combobox" aria-autocomplete="list" aria-controls="crm-search-listbox"
                       x-bind:aria-expanded="(open && hasOptions()).toString()"
                       x-bind:aria-activedescendant="activeId()"
                       x-bind:aria-busy="busy().toString()"
                       aria-label="{{ __('crm.search.label') }}"
                       aria-keyshortcuts="Control+K Meta+K /"
                       x-on:input="onInput()" x-on:focus="open = true" x-on:keydown="onKeydown($event)"
                       data-search-input>
                <span x-show="busy()" x-cloak class="size-3.5 flex-none animate-spin rounded-full border-2 border-line border-t-primary motion-reduce:animate-none" aria-hidden="true"></span>
                <button type="button" x-show="query !== ''" x-cloak x-on:click="clear()"
                        class="-mr-1.5 flex size-8 flex-none cursor-pointer items-center justify-center rounded-md text-ink-soft hover:bg-muted-bg max-[900px]:size-10"
                        aria-label="{{ __('crm.search.clear') }}">
                    <x-crm.icon name="close" :size="14" />
                </button>
                <kbd x-show="query === ''" class="hidden flex-none rounded-md border border-line bg-white px-1.5 py-px font-sans text-[11px] font-semibold text-ink-soft min-[901px]:inline" aria-hidden="true" x-text="isMac ? '⌘K' : 'Ctrl K'">Ctrl K</kbd>
            </div>
            <button type="button" x-on:click="closeSheet()" class="flex min-h-11 flex-none cursor-pointer items-center rounded-lg px-3 text-[15px] font-semibold text-primary hover:bg-primary-light min-[901px]:hidden" data-search-close>
                {{ __('crm.search.close') }}
            </button>
        </div>

        {{-- Panel: 600px drop-down on desktop, the rest of the sheet on phones. --}}
        <div x-show="open || (sheetOpen && ! isDesktop)" x-cloak x-on:mousedown="if ($event.button === 0) { $event.preventDefault() }"
             class="flex flex-col overflow-hidden bg-white max-[900px]:min-h-0 max-[900px]:flex-1 min-[901px]:absolute min-[901px]:top-full min-[901px]:left-0 min-[901px]:z-40 min-[901px]:mt-1.5 min-[901px]:max-h-[calc(100dvh-var(--spacing-topbar)-24px)] min-[901px]:w-[600px] min-[901px]:max-w-[calc(100vw-var(--spacing-sidebar)-2.5rem)] min-[901px]:rounded-[11px] min-[901px]:border min-[901px]:border-line min-[901px]:shadow-lg"
             data-search-panel>
            <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain">
                {{-- Under 3 characters (no request is sent): hint, "N more", the user's groups. --}}
                <div x-show="state() === 'short'" class="px-4 py-3.5 text-sm">
                    <p class="text-ink-soft">{{ __('crm.search.hint') }}</p>
                    <p x-show="moreChars() !== ''" x-text="moreChars()" class="mt-1 font-semibold"></p>
                    @include('livewire.crm.partials.search-scopes')
                </div>

                <div x-show="state() === 'error'" x-cloak class="px-4 py-3.5 text-sm" data-search-error>
                    <p class="flex items-center gap-2 font-semibold text-bad-fg"><x-crm.icon name="warn" :size="15" />{{ __('crm.search.error') }}</p>
                    <button type="button" x-on:click="retry()" class="mt-2.5 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg min-[901px]:min-h-9">{{ __('crm.search.try_again') }}</button>
                </div>

                <div x-show="state() === 'loading'" x-cloak class="space-y-2 p-3" aria-hidden="true">
                    @foreach (range(1, 3) as $skeleton)
                        <div class="h-12 animate-pulse rounded-lg bg-muted-bg motion-reduce:animate-none"></div>
                    @endforeach
                </div>

                {{-- Server part: results / nothing found / too many searches for the last term sent. --}}
                <div wire:key="crm-search-results-{{ \Illuminate\Support\Str::random(8) }}"
                     x-init="$nextTick(() => rendered($el))"
                     x-show="state() === 'results'"
                     x-bind:class="isStale() && 'pointer-events-none opacity-50'"
                     data-term="{{ $searched }}" data-announce="{{ $announcement }}" @if ($throttled) data-throttled @endif>
                    @if ($throttled)
                        <p class="flex items-center gap-2 px-4 py-3.5 text-sm font-semibold text-bad-fg" data-search-throttled><x-crm.icon name="warn" :size="15" />{{ __('crm.search.throttled') }}</p>
                    @elseif ($searched !== '' && $results === [])
                        <div class="px-4 py-3.5 text-sm" data-search-none>
                            <p class="font-semibold">{{ __('crm.search.none_title', ['term' => $searched]) }}</p>
                            <p class="mt-1 text-ink-soft">{{ __('crm.search.none_hint') }}</p>
                            @include('livewire.crm.partials.search-scopes')
                        </div>
                    @endif

                    <div id="crm-search-listbox" x-on:click="onOptionClick($event)" role="listbox" aria-label="{{ __('crm.search.label') }}" @if ($results === []) hidden @endif>
                        @foreach ($results as $groupIndex => $group)
                            <div role="group" aria-labelledby="crm-search-group-{{ $groupIndex }}" class="border-b border-line py-1 last:border-b-0" data-search-group="{{ $group['key'] }}">
                                <div id="crm-search-group-{{ $groupIndex }}" role="presentation" class="px-4 pt-2 pb-1 text-[11px] font-bold tracking-wider text-slate-500 uppercase">{{ $group['label'] }}</div>
                                @foreach ($group['rows'] as $row)
                                    @php($index = $optionIndex++)
                                    <a href="{{ $row['url'] }}" id="crm-search-option-{{ $index }}" role="option" tabindex="-1"
                                       x-bind:aria-selected="(active === {{ $index }}).toString()"
                                       x-bind:class="active === {{ $index }} ? 'bg-primary-light border-primary' : 'border-transparent'"
                                       x-on:mouseenter="active = {{ $index }}"
                                       class="flex min-h-12 items-center gap-3 border-l-[3px] px-3.5 py-2 hover:bg-primary-light max-[900px]:min-h-14"
                                       @if ($row['exact']) data-exact @endif data-search-row>
                                        <x-crm.icon :name="$groupIcons[$group['key']]" :size="15" class="text-ink-soft" />
                                        <span class="min-w-0 flex-1">
                                            <span class="flex min-w-0 items-center gap-1.5">
                                                <span @class(['truncate text-sm font-semibold', 'text-ink-soft' => $row['inactive'], 'text-ink' => ! $row['inactive']])>{{ \App\Services\Search\CrmSearch::mark($row['title'], $searched) }}</span>
                                                @if ($row['exact'])
                                                    <span class="flex-none rounded-full bg-primary px-1.5 py-px text-[10px] font-bold whitespace-nowrap text-white">{{ __('crm.search.exact') }}</span>
                                                @endif
                                            </span>
                                            <span class="block truncate text-xs text-ink-soft">
                                                @foreach ($row['meta'] as $part){{ $loop->first ? '' : ' · ' }}{{ \App\Services\Search\CrmSearch::mark($part, $searched) }}@endforeach
                                                @if ($row['matched']){{ $row['meta'] === [] ? '' : ' · ' }}{{ $row['matched']['label'] }} {{ \App\Services\Search\CrmSearch::mark($row['matched']['value'], $searched) }}@endif
                                            </span>
                                        </span>
                                        <span class="flex flex-none flex-col items-end gap-1">
                                            @if ($row['amount'] !== null)
                                                <x-crm.money :amount="$row['amount']" class="text-[13px] font-semibold" />
                                            @endif
                                            <span class="flex gap-1 whitespace-nowrap">
                                                @foreach ($row['badges'] as $badge)
                                                    <x-crm.badge :tone="$badge['tone']">{{ $badge['label'] }}</x-crm.badge>
                                                @endforeach
                                            </span>
                                        </span>
                                    </a>
                                @endforeach
                                @foreach ($group['links'] as $link)
                                    @php($index = $optionIndex++)
                                    <a href="{{ $link['url'] }}" id="crm-search-option-{{ $index }}" role="option" tabindex="-1"
                                       x-bind:aria-selected="(active === {{ $index }}).toString()"
                                       x-bind:class="active === {{ $index }} ? 'bg-primary-light border-primary' : 'border-transparent'"
                                       x-on:mouseenter="active = {{ $index }}"
                                       class="flex min-h-11 items-center border-l-[3px] px-3.5 text-[13px] font-semibold text-primary hover:bg-primary-light"
                                       data-search-see-all>
                                        {{ $link['label'] }} <span aria-hidden="true">&nbsp;→</span>
                                    </a>
                                @endforeach
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <div x-show="state() === 'results' && hasOptions()" class="hidden flex-none items-center gap-3 border-t border-line bg-canvas px-4 py-2 text-[11px] text-ink-soft min-[901px]:flex" aria-hidden="true">
                {{ __('crm.search.keys') }}
            </div>
        </div>
    </div>

    <div class="sr-only" role="status" aria-live="polite" x-text="announcement"></div>
</div>
