<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.integrations') }} / {{ __('crm.nav.telegram') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('telegram.crm.conversations.title') }}</h1>
        <p class="mt-1 text-sm text-ink-soft">{{ __('telegram.crm.conversations.intro') }}</p>
    </div>

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('telegram.crm.conversations.search') }}"
                           aria-label="{{ __('telegram.crm.conversations.search') }}" aria-describedby="telegram-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="telegram-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('telegram.crm.conversations.columns.source') }}">
                @foreach (array_merge([null], $sources) as $sourceOption)
                    @php($value = $sourceOption?->value ?? '')
                    <button type="button" wire:click="filterBySource('{{ $value }}')" wire:key="source-chip-{{ $value ?: 'all' }}"
                            class="{{ $chipClass($source === $value) }}" aria-pressed="{{ $source === $value ? 'true' : 'false' }}">
                        {{ $sourceOption?->label() ?? __('telegram.crm.conversations.all') }}
                    </button>
                @endforeach
                <button type="button" wire:click="toggleUnread" class="{{ $chipClass($unread) }} border-dashed" aria-pressed="{{ $unread ? 'true' : 'false' }}" data-chip="unread">
                    {{ __('telegram.crm.conversations.unread') }}@if ($unreadTotal) <span class="ml-1 rounded-full bg-primary px-1.5 text-[11px] text-white tabular-nums">{{ $unreadTotal }}</span>@endif
                </button>
            </div>
        </div>

        @if ($this->conversations->isEmpty())
            @if ($source !== '' || $unread || \App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('telegram.crm.conversations.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('telegram.crm.conversations.clear_filters') }}</button>
                </div>
            @else
                <x-crm.empty-state icon="telegram" :title="__('telegram.crm.conversations.empty_title')" :hint="__('telegram.crm.conversations.empty_hint')" data-empty="none" />
            @endif
        @else
            {{-- Below 48rem: stacked cards; the whole card opens the conversation. --}}
            <ul class="divide-y divide-line @3xl:hidden">
                @foreach ($this->conversations as $conversation)
                    @include('livewire.crm.telegram.partials.list-item', ['conversation' => $conversation, 'layout' => 'card'])
                @endforeach
            </ul>

            <div class="relative hidden overflow-x-auto @3xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (['person', 'source', 'last_message', 'messages', 'last_activity'] as $column)
                                <th @class(['border-b border-line px-4.5 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase', 'text-right' => $column === 'messages', 'text-left' => $column !== 'messages']) wire:key="col-{{ $column }}">
                                    {{ __("telegram.crm.conversations.columns.{$column}") }}
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->conversations as $conversation)
                            @include('livewire.crm.telegram.partials.list-item', ['conversation' => $conversation, 'layout' => 'row'])
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->conversations->firstItem() ?? 0, 'to' => $this->conversations->lastItem() ?? 0, 'total' => $this->conversations->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->conversations->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->conversations->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
