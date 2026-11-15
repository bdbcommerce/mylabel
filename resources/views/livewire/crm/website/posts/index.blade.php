{{--
    Posts (S6): news, articles and client cases. Search (3+ characters), Type select, status chips with counts and a
    dashed "Missing translation" chip; phones get two selects plus the chip. Table above 56rem, cards below.
--}}
@php
    $chip = 'inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-full border px-3 text-[13px] font-semibold sm:min-h-8';
    $selectClass = 'min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:w-auto sm:text-[13px]';
@endphp
<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.website') }} / {{ __('crm.nav.website-posts') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.website-posts') }}</h1>
            <p class="mt-1 text-sm text-ink-soft">{{ __('cms.posts.list.intro') }}</p>
        </div>
        @if ($canManage)
            <a href="{{ route('crm.website.posts.create', ['type' => $type !== '' ? $type : 'news']) }}" data-action="new-post"
               class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">
                + {{ __('cms.posts.list.new') }}
            </a>
        @endif
    </div>

    <p class="sr-only" role="status" data-notice-live>{{ $notice }}</p>
    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-notice>{{ $notice }}</div>
    @endif
    @unless ($canManage)
        <p class="mb-4 text-[13px] text-ink-soft" data-view-only>{{ __('cms.view_only') }}</p>
    @endunless

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        @if ($hasAny)
            <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
                <div class="w-full @3xl:w-auto @3xl:max-w-xs @3xl:min-w-56 @3xl:flex-1">
                    <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                        <x-crm.icon name="search" :size="14" />
                        <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('cms.posts.list.search') }}"
                               aria-label="{{ __('cms.posts.list.search') }}" aria-describedby="posts-search-hint"
                               class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                    </div>
                    <p id="posts-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
                </div>

                <label for="posts-type" class="sr-only">{{ __('cms.posts.fields.type') }}</label>
                <select id="posts-type" wire:model.live="type" class="{{ $selectClass }} @3xl:w-auto" data-filter="type">
                    <option value="">{{ __('cms.posts.list.all_types') }}</option>
                    @foreach ($types as $postType)
                        <option value="{{ $postType->value }}">{{ __("cms.posts.types_plural.{$postType->value}") }}</option>
                    @endforeach
                </select>

                {{-- Phones: status select. --}}
                <label for="posts-status" class="sr-only">{{ __('cms.posts.list.status') }}</label>
                <select id="posts-status" wire:model.live="status" class="{{ $selectClass }} @3xl:hidden" data-filter="status-select">
                    <option value="">{{ __('cms.posts.list.all') }} ({{ $counts[''] }})</option>
                    @foreach (\App\Livewire\Crm\Website\Posts\Index::STATUSES as $statusKey)
                        <option value="{{ $statusKey }}">{{ __("cms.posts.list.chips.{$statusKey}") }} ({{ $counts[$statusKey] }})</option>
                    @endforeach
                </select>

                <div class="hidden flex-wrap gap-1.5 @3xl:flex" role="group" aria-label="{{ __('cms.posts.list.status') }}">
                    @foreach (['' => 'all', ...array_combine(\App\Livewire\Crm\Website\Posts\Index::STATUSES, \App\Livewire\Crm\Website\Posts\Index::STATUSES)] as $statusKey => $label)
                        <button type="button" wire:click="$set('status', '{{ $statusKey }}')" aria-pressed="{{ $status === $statusKey ? 'true' : 'false' }}" wire:key="chip-{{ $label }}" data-chip="{{ $label }}"
                                @class([$chip, 'border-primary bg-primary-light text-primary-dark' => $status === $statusKey, 'border-line bg-white text-ink-soft hover:bg-muted-bg' => $status !== $statusKey])>
                            {{ __("cms.posts.list.chips.{$label}") }} <span class="tabular-nums">{{ $counts[$statusKey] }}</span>
                        </button>
                    @endforeach
                </div>

                <button type="button" wire:click="$toggle('missing')" aria-pressed="{{ $missing ? 'true' : 'false' }}" data-chip="missing"
                        @class([$chip, 'border-dashed', 'border-primary bg-primary-light text-primary-dark' => $missing, 'border-slate-400 bg-white text-ink-soft hover:bg-muted-bg' => ! $missing])>
                    {{ __('cms.posts.list.chips.missing') }}
                </button>
            </div>
        @endif

        @if ($posts->isEmpty())
            @if ($filtering)
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('cms.posts.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('cms.posts.list.clear') }}</button>
                </div>
            @else
                <x-crm.empty-state icon="newspaper" :title="__('cms.posts.list.empty_title')" :hint="__('cms.posts.list.empty_hint')" data-empty="none" />
            @endif
        @else
            {{-- Below 56rem: cards. --}}
            <ul class="divide-y divide-line @4xl:hidden" data-layout="cards">
                @foreach ($posts as $post)
                    @include('livewire.crm.website.posts.partials.row', ['layout' => 'card'])
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto @4xl:block" data-layout="table">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['post', 'type', 'languages', 'status', 'published', 'updated'] as $column)
                                <th class="border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __("cms.posts.list.columns.{$column}") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($posts as $post)
                            @include('livewire.crm.website.posts.partials.row', ['layout' => 'row'])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($posts->hasPages())
            <div class="border-t border-line px-3 py-3 sm:px-4.5">{{ $posts->links() }}</div>
        @elseif ($posts->isNotEmpty())
            <div class="border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5">{{ trans_choice('cms.posts.list.total', $posts->total(), ['count' => $posts->total()]) }}</div>
        @endif
    </div>
</div>
