<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }} / {{ __('crm.nav.offers') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.offers') }}</h1>
        </div>
        @can('create', \App\Models\Offer::class)
            <a href="{{ route('crm.offers.create') }}"
               class="inline-flex min-h-11 w-full items-center justify-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-0 sm:w-auto sm:py-2 sm:text-[13px]">
                + {{ __('crm.offers.new') }}
            </a>
        @endcan
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="flex w-full items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft sm:w-auto sm:max-w-xs sm:min-w-40 sm:flex-1" x-data x-on:click="$refs.search.focus()">
                <x-crm.icon name="search" :size="14" />
                <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('crm.offers.search') }}"
                       aria-label="{{ __('crm.offers.search') }}" class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
            </div>

            {{-- Phones: one dropdown instead of a wrapping row of chips. --}}
            <select x-data x-on:change="const v = $event.target.value; v.startsWith('sync:') ? ($wire.set('status', ''), $wire.set('sync', v.slice(5))) : ($wire.set('sync', ''), $wire.set('status', v))" aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                <option value="" @selected($sync === '' && $status === '')>{{ __('crm.offers.all_statuses') }}</option>
                @foreach ($statuses as $statusOption)
                    <option value="{{ $statusOption->value }}" @selected($sync === '' && $status === $statusOption->value) wire:key="status-option-{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                @endforeach
                <option value="{{ $archivedFilter }}" @selected($sync === '' && $status === $archivedFilter)>{{ __('crm.offers.archived') }}</option>
                @include('livewire.crm.partials.sync-options', ['for' => \App\Models\Offer::class, 'only' => ['problem', 'waiting']])
            </select>

            <div class="hidden sm:contents">
                @foreach (array_merge([null], $statuses) as $statusOption)
                    @php($value = $statusOption?->value ?? '')
                    <button type="button" wire:click="filterByStatus('{{ $value }}')" wire:key="status-chip-{{ $value ?: 'all' }}"
                            @class([
                                'inline-flex cursor-pointer items-center rounded-full border px-3 py-1.5 text-[12.5px] font-semibold',
                                'border-primary bg-primary-light text-primary-dark' => $status === $value,
                                'border-line bg-white text-ink-soft hover:bg-muted-bg' => $status !== $value,
                            ])>
                        {{ $statusOption?->label() ?? __('crm.offers.all_statuses') }}
                    </button>
                @endforeach
                <button type="button" wire:click="filterByStatus('{{ $archivedFilter }}')" wire:key="status-chip-archived"
                        @class([
                            'inline-flex cursor-pointer items-center gap-1 rounded-full border border-dashed px-3 py-1.5 text-[12.5px] font-semibold',
                            'border-primary bg-primary-light text-primary-dark' => $status === $archivedFilter,
                            'border-line bg-white text-ink-soft hover:bg-muted-bg' => $status !== $archivedFilter,
                        ])>
                    {{ __('crm.offers.archived') }}
                </button>
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\Offer::class])
            </div>

            {{-- S4: storefront requests (any status); combines with the status filter. --}}
            <button type="button" wire:click="toggleWebsite" data-filter="website" aria-pressed="{{ $source === 'website' ? 'true' : 'false' }}"
                    @class([
                        'inline-flex min-h-11 cursor-pointer items-center gap-1 rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5',
                        'border-primary bg-primary-light text-primary-dark' => $source === 'website',
                        'border-line bg-white text-ink-soft hover:bg-muted-bg' => $source !== 'website',
                    ])>
                {{ __('website.crm.offer.from_website') }}
                @if ($unassignedWebsite)
                    <span class="rounded-full bg-warn-bg px-1.5 text-[11px] text-warn-fg tabular-nums" title="{{ __('website.crm.offer.unassigned_hint') }}" data-unassigned-website>{{ $unassignedWebsite }}</span>
                @endif
            </button>

            @include('livewire.crm.clients.partials.company-filter-chip')
        </div>

        @if ($this->offers->isEmpty())
            <x-crm.empty-state icon="offers" />
        @else
            {{-- Phones and tablets (list narrower than 56rem): stacked cards; the whole card opens the quick view. --}}
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->offers as $offer)
                    <li wire:key="offer-card-{{ $offer->id }}">
                        <a href="{{ route('crm.offers', array_filter(['q' => $search, 'status' => $status, 'offer' => $offer->id])) }}" x-on:click.prevent="$wire.openOffer(@js($offer->id))" data-offer-link="{{ $offer->id }}"
                           @class(['flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg', 'border-l-4 border-primary bg-primary-light/60' => $selected === $offer->id])>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $offer->number }}</span>
                                    <x-crm.money :amount="$offer->total" class="text-sm font-semibold" />
                                </div>
                                <div class="mt-0.5 truncate text-sm text-ink">{{ $offer->company?->displayName() }}</div>
                                <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                    <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
                                    @if ($offer->isFromWebsite())
                                        <x-crm.badge tone="info" data-website-badge>{{ __('website.crm.offer.from_website') }}</x-crm.badge>
                                    @endif
                                    @if ($offer->isOverdue())
                                        <x-crm.badge tone="warn">{{ __('crm.offers.overdue') }}</x-crm.badge>
                                    @endif
                                    @if ($offer->isArchived())
                                        <x-crm.badge tone="muted">{{ __('crm.offers.archived') }}</x-crm.badge>
                                    @endif
                                    @if ($offer->public_code !== null)
                                        <x-crm.badge :tone="['live' => 'ok', 'off' => 'warn', 'waiting' => 'info'][$offer->linkState()] ?? 'muted'">{{ __('crm.columns.link') }}: {{ __('crm.offer_ui.link.state.'.$offer->linkState()) }}</x-crm.badge>
                                    @endif
                                    <span class="text-xs text-ink-soft">{{ $offer->created_at?->translatedFormat('j M Y') }}</span>
                                </div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$offer" /></div>
                    </li>
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto @4xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach (array_filter(['document' => 'left', 'client' => 'left', 'status' => 'left', 'valid_until' => 'left', 'manager' => $showManager ? 'left' : null, 'link' => 'left', 'total' => 'right']) as $column => $align)
                                <th @class(['border-b border-line px-4.5 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase', 'text-left' => $align === 'left', 'text-right' => $align === 'right']) wire:key="col-{{ $column }}">
                                    {{ __("crm.columns.{$column}") }}
                                @if ($column === 'status')<x-crm.sync-hint :for="\App\Models\Offer::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->offers as $offer)
                            <tr wire:key="offer-{{ $offer->id }}" x-on:click="if (! $event.target.closest('a, button')) { $wire.openOffer(@js($offer->id)) }"
                                @class(['cursor-pointer border-b border-line last:border-b-0 hover:bg-canvas', 'bg-primary-light/60 shadow-[inset_4px_0_0_var(--color-primary)]' => $selected === $offer->id])>
                                <td class="px-4.5 py-3 font-mono font-semibold whitespace-nowrap">
                                    <a href="{{ route('crm.offers', array_filter(['q' => $search, 'status' => $status, 'offer' => $offer->id])) }}" x-on:click.prevent="$wire.openOffer(@js($offer->id))" data-offer-link="{{ $offer->id }}" class="text-primary hover:underline">{{ $offer->number }}</a>
                                </td>
                                <td class="max-w-64 truncate px-4.5 py-3">{{ $offer->company?->displayName() }}</td>
                                <td class="px-4.5 py-3 whitespace-nowrap">
                                    <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
                                    @if ($offer->isFromWebsite())
                                        <x-crm.badge tone="info" class="ml-1" data-website-badge>{{ __('website.crm.offer.from_website') }}</x-crm.badge>
                                    @endif
                                    @if ($offer->isOverdue())
                                        <x-crm.badge tone="warn" class="ml-1">{{ __('crm.offers.overdue') }}</x-crm.badge>
                                    @endif
                                    @if ($offer->isArchived())
                                        <x-crm.badge tone="muted" class="ml-1">{{ __('crm.offers.archived') }}</x-crm.badge>
                                    @endif
                                <div class="mt-1" data-sync-cell><x-crm.sync-status :document="$offer" compact /></div></td>
                                <td class="px-4.5 py-3 whitespace-nowrap text-ink-soft">{{ $offer->valid_until?->translatedFormat('j M Y') ?? '—' }}</td>
                                @if ($showManager)
                                    <td class="max-w-48 truncate px-4.5 py-3 text-ink-soft">{{ $offer->manager?->name ?? '—' }}</td>
                                @endif
                                <td class="px-4.5 py-3 whitespace-nowrap" data-link-state="{{ $offer->linkState() }}">
                                    @if (in_array($offer->linkState(), ['live', 'off'], true))
                                        <x-crm.badge :tone="$offer->linkState() === 'live' ? 'ok' : 'warn'">{{ __('crm.offer_ui.link.state.'.$offer->linkState()) }}</x-crm.badge>
                                    @else
                                        <span class="text-ink-soft">—</span>
                                    @endif
                                </td>
                                <td class="px-4.5 py-3 text-right font-semibold"><x-crm.money :amount="$offer->total" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->offers->firstItem() ?? 0, 'to' => $this->offers->lastItem() ?? 0, 'total' => $this->offers->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->offers->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->offers->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>

    {{-- Quick view (user, 2026-10-18): a modal panel over the dimmed list at every width, 440px from the right
         (full screen on phones). Focus moves to its heading and is trapped; the list behind is inert. Esc, Close or
         a click on the dim close it and focus returns to the row's number. Same commands as the full page. --}}
    @if ($offer = $this->selectedOffer)
        <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $offer->id }}" data-quick-view
             x-data="{
                 close() {
                     const id = @js($offer->id);
                     $wire.closeOffer().then(() => [...document.querySelectorAll(`[data-offer-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true }));
                 },
             }"
             x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
             x-on:keydown.escape.window="if (! $store.confirm.open) { close() }">
            <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
            <aside role="dialog" aria-modal="true" aria-labelledby="quick-view-title" x-trap.inert.noscroll="true"
                   class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[440px] sm:border-l sm:border-line">
                <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
                    <div class="min-w-0 flex-1">
                        <h2 id="quick-view-title" x-ref="heading" tabindex="-1" class="font-mono text-lg leading-tight font-bold outline-none">
                            <span class="sr-only">{{ __('crm.offer_ui.quick_view_label', ['number' => '']) }}</span>{{ $offer->number }}
                        </h2>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                            <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
                            @if ($offer->isOverdue())<x-crm.badge tone="warn">{{ __('crm.offers.overdue') }}</x-crm.badge>@endif
                            @if ($offer->isArchived())<x-crm.badge tone="muted">{{ __('crm.offers.archived') }}</x-crm.badge>@endif
                            <x-crm.sync-status :document="$offer" />
                            <x-crm.money :amount="$offer->total" class="ml-auto text-sm font-bold" />
                        </div>
                        <a href="{{ route('crm.offers.show', $offer) }}" class="mt-1.5 inline-flex min-h-11 items-center gap-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-0" data-action="open-full-page">
                            {{ __('crm.offer_ui.open_full_page') }} <x-crm.icon name="chevron-right" :size="13" />
                        </a>
                    </div>
                    <button type="button" x-on:click="close()" class="-mr-1 flex min-h-11 flex-none cursor-pointer items-center gap-1 rounded-lg px-2 text-sm font-semibold text-ink-soft hover:bg-muted-bg sm:size-9 sm:justify-center sm:px-0"
                            aria-label="{{ __('crm.offer_ui.close_quick_view') }}">
                        <x-crm.icon name="close" :size="18" /><span class="sm:sr-only">{{ __('crm.offer_ui.close_quick_view') }}</span>
                    </button>
                </div>

                @if ($notice)
                    <div class="mx-4 mt-3 rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2.5 text-sm text-ok-fg sm:mx-4.5" role="status">{{ $notice }}</div>
                @endif
                @error('transition')
                    <div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-sm text-bad-fg sm:mx-4.5" role="alert">{{ $message }}</div>
                @enderror

                <div class="doc-actions mt-3 flex flex-col gap-2 px-4 sm:px-4.5">
                    @include('livewire.crm.offers.partials.actions', ['offer' => $offer, 'quick' => true])
                </div>

                <div class="mt-4">
                    @include('livewire.crm.offers.partials.sections', ['offer' => $offer, 'quick' => true])
                    <section class="border-t border-line">
                        <h3 class="px-4 pt-3 pb-1 text-[15px] font-bold sm:px-4.5">{{ __('crm.documents.lines') }} ({{ $offer->items->count() }})</h3>
                        <x-crm.document-lines :document="$offer" :items="$offer->items" :totals="false" />
                    </section>
                </div>
            </aside>
        </div>
    @endif
</div>
