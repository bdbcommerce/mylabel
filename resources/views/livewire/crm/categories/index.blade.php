{{--
    CRM Categories (Storefront Phase 2a): the two-level tree in shop order. Cards below 56rem, a table above.
    Earlier/later and Edit only with categories.manage; hidden while searching (the order is the siblings', not the
    filtered list's).
--}}
<div>
    <x-shop.icon-sprite />

    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.catalog') }} / {{ __('crm.nav.categories') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.categories') }}</h1>
            <p class="mt-1 text-sm text-ink-soft">{{ __('categories.list.intro') }}</p>
        </div>
        @if ($canManage)
            <a href="{{ route('crm.categories.create') }}" data-action="add-category"
               class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">
                + {{ __('categories.list.add') }}
            </a>
        @endif
    </div>

    <p class="sr-only" role="status" data-notice-live>{{ $notice }}</p>
    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true" data-notice>{{ $notice }}</div>
    @endif

    @php($tree = $this->tree)
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('categories.list.search') }}"
                           aria-label="{{ __('categories.list.search') }}" aria-describedby="categories-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="categories-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>
        </div>

        @if ($tree->isEmpty())
            @if ($searching)
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('categories.list.no_match') }}</p>
                    <button type="button" wire:click="$set('search', '')" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('categories.list.clear_search') }}</button>
                </div>
            @else
                <x-crm.empty-state icon="categories" :title="__('categories.list.empty_title')" :hint="__('categories.list.empty_hint')" data-empty="none" />
            @endif
        @else
            @php($rows = $tree->flatMap(fn ($group) => [['category' => $group, 'parent' => null, 'siblings' => $tree], ...$group->children->map(fn ($child) => ['category' => $child, 'parent' => $group, 'siblings' => $group->children])->all()]))
            @php($reorder = $canManage && ! $searching)

            {{-- Below 56rem: cards. --}}
            <ul class="divide-y divide-line @4xl:hidden" data-layout="cards">
                @foreach ($rows as $row)
                    @include('livewire.crm.categories.partials.row', [...$row, 'layout' => 'card'])
                @endforeach
            </ul>

            <div class="relative hidden overflow-x-auto @4xl:block" data-layout="table">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['name', 'products', 'status', 'actions'] as $column)
                                <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase', 'text-right' => $column === 'products']) wire:key="col-{{ $column }}">
                                    @if ($column === 'actions')<span class="sr-only">{{ __('categories.list.columns.actions') }}</span>@else{{ __("categories.list.columns.{$column}") }}@endif
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @include('livewire.crm.categories.partials.row', [...$row, 'layout' => 'row'])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            {{ trans_choice('categories.list.total', $tree->count(), ['count' => $tree->count(), 'children' => $tree->sum(fn ($group) => $group->children->count())]) }}
        </div>
    </div>
</div>
