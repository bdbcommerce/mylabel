{{--
    Tenders list (S15 spec screen 2): toolbar = search + chips (toggle buttons in a labelled group; one select on
    phones), cards below 56rem of list width, the table above. The key ("lot · title", D34) is the link to the page; a
    row click opens the quick view (?tender=, facts + Ochish only, D5).
--}}
<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.tenders') }}</h1>
        </div>
        @can('create', \App\Models\Tender::class)
            <a href="{{ route('crm.tenders.create') }}" class="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:w-auto sm:min-h-10 sm:text-[13px]" data-action="new-tender">
                {{ __('tenders_ui.new') }}
            </a>
        @endcan
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    @php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
    @php($chipLabel = fn (string $chip) => __("tenders_ui.chips.{$chip}").(isset($this->chipCounts[$chip]) && $this->chipCounts[$chip] > 0 ? ' · '.$this->chipCounts[$chip] : ''))
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-sm sm:min-w-64 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('tenders_ui.list.search') }}"
                           x-init="if (! window.matchMedia('(min-width: 640px)').matches) { $el.placeholder = @js(__('tenders_ui.list.search_short')) }"
                           aria-label="{{ __('tenders_ui.list.search') }}" aria-describedby="tenders-search-hint" data-tenders-search
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="tenders-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <label for="tenders-filter" class="sr-only">{{ __('tenders_ui.list.filter') }}</label>
            <select id="tenders-filter" x-data x-on:change="$wire.setFilter($event.target.value)"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:hidden">
                @foreach ($chips as $chip)
                    <option value="{{ $chip }}" @selected($filter === $chip) wire:key="chip-option-{{ $chip }}">{{ $chipLabel($chip) }}</option>
                @endforeach
            </select>

            <div class="hidden flex-wrap gap-2 sm:flex" role="group" aria-label="{{ __('tenders_ui.list.filter') }}">
                @foreach ($chips as $chip)
                    <button type="button" wire:click="setFilter('{{ $chip }}')" wire:key="chip-{{ $chip }}" class="{{ $chipClass($filter === $chip) }}" aria-pressed="{{ $filter === $chip ? 'true' : 'false' }}" data-chip="{{ $chip }}">{{ $chipLabel($chip) }}</button>
                @endforeach
            </div>
        </div>

        <div wire:loading.class="opacity-60 pointer-events-none" wire:target="search,setFilter" wire:loading.attr="aria-busy">
        @if ($this->tenders->isEmpty())
            <div class="px-4 py-12 text-center" data-empty>
                <p class="font-semibold">{{ $searching ? __('tenders_ui.list.empty_search', ['q' => \App\Services\Search\SearchTerm::clean($search)]) : __('tenders_ui.list.empty', ['chip' => __("tenders_ui.chips.{$filter}")]) }}</p>
                <p class="mt-1 text-sm text-ink-soft">{{ __('tenders_ui.list.empty_hint') }}</p>
                @if ($searching)
                    <div class="mt-3 flex flex-wrap justify-center gap-2">
                        @if ($filter !== 'all')
                            <button type="button" wire:click="setFilter('all')" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" data-action="search-all">{{ __('tenders_ui.list.search_all') }}</button>
                        @endif
                        <button type="button" wire:click="clearSearch" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('tenders_ui.list.clear_search') }}</button>
                    </div>
                @else
                    @can('create', \App\Models\Tender::class)
                        <a href="{{ route('crm.tenders.create') }}" class="mt-3 inline-flex min-h-11 items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-empty-new>{{ __('tenders_ui.new') }}</a>
                    @endcan
                @endif
            </div>
        @else
            @if ($filter === 'manager_inactive')
                <p class="mx-3 mt-3 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg sm:mx-4.5" data-manager-inactive-hint>{{ __('tenders_ui.list.manager_inactive_hint') }}</p>
            @endif
            @php($viewer = auth()->user())
            @php($rowFlags = fn ($tender) => $view::flags($tender, $tender->offer_id ? ($this->orders[$tender->offer_id] ?? null) : null, in_array($tender->id, $this->wonAfterExpiry, true), $viewer))
            <ul class="divide-y divide-line @5xl:hidden">
                @foreach ($this->tenders as $tender)
                    @php($deadlineFlag = $view::deadlineFlag($tender))
                    <li wire:key="tender-card-{{ $tender->id }}">
                        <button type="button" wire:click="openTender('{{ $tender->id }}')" class="flex w-full cursor-pointer flex-col gap-1 px-3 py-3.5 text-left active:bg-muted-bg" data-tender-link="{{ $tender->id }}">
                            <span class="flex w-full flex-wrap items-center justify-between gap-2">
                                <span @class(['text-[15px] font-semibold text-primary [overflow-wrap:anywhere]', 'font-mono' => filled($tender->external_ref)])>{{ $tender->key() }}</span>
                                <x-crm.badge :tone="$tender->status->tone()">{{ $tender->status->label() }}</x-crm.badge>
                            </span>
                            @if (filled($tender->external_ref))
                                <span class="text-sm break-words">{{ $tender->title }}</span>
                            @endif
                            <span class="truncate text-[13px] text-ink-soft">{{ collect([$tender->company?->displayName(), $tender->platform])->filter()->implode(' · ') }}</span>
                            <span class="flex w-full flex-wrap items-center gap-1.5 text-[13px] text-ink-soft">
                                @if ($deadlineFlag)<x-crm.badge :tone="$deadlineFlag[1]">{{ $deadlineFlag[0] }}</x-crm.badge>@endif
                                @foreach ($rowFlags($tender) as [$flagLabel, $flagTone])<x-crm.badge :tone="$flagTone">{{ $flagLabel }}</x-crm.badge>@endforeach
                                <span>{{ $view::moment($tender->deadline_at, false) }}</span>
                                @if ($tender->amount !== null)<span class="ml-auto font-semibold text-ink"><span class="sr-only">{{ __('tenders_ui.list.columns.amount') }}: </span><x-crm.money :amount="$tender->amount" :currency="false" /></span>@endif
                            </span>
                        </button>
                    </li>
                @endforeach
            </ul>

            <div class="hidden @5xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]" data-tenders-table>
                    {{-- M1: fixed widths for the short columns (status fits "Tayyorlanmoqda"), key and client share the rest; the platform sits under the client. --}}
                    <colgroup><col><col><col class="w-36"><col class="w-32"><col class="w-36"><col class="w-28"><col class="w-36"></colgroup>
                    <thead>
                        <tr>
                            @foreach (['key', 'client', 'deadline', 'amount', 'offer', 'manager', 'status'] as $column)
                                <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => $column === 'amount']) wire:key="col-{{ $column }}" @if ($column === 'amount') title="{{ __('tenders_ui.list.columns.amount') }}" @endif>@if ($column === 'amount')<span aria-hidden="true">{{ __('tenders_ui.fields.amount_short') }}</span><span class="sr-only">{{ __('tenders_ui.list.columns.amount') }}</span>@else{{ __("tenders_ui.list.columns.{$column}") }}@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->tenders as $tender)
                            @php($deadlineFlag = $view::deadlineFlag($tender))
                            @php($order = $tender->offer_id ? ($this->orders[$tender->offer_id] ?? null) : null)
                            @php($offerOpen = $tender->offer && ! $tender->offer->trashed() && $tender->offer->isVisibleTo($viewer))
                            <tr wire:key="tender-{{ $tender->id }}" wire:click="openTender('{{ $tender->id }}')" class="cursor-pointer border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3">
                                    <a href="{{ route('crm.tenders.show', $tender) }}" x-on:click.stop @class(['font-semibold text-primary [overflow-wrap:anywhere] hover:underline', 'font-mono' => filled($tender->external_ref)]) data-tender-link="{{ $tender->id }}">{{ $tender->key() }}</a>
                                    @if (filled($tender->external_ref))<span class="mt-0.5 line-clamp-2 block text-xs break-words text-ink-soft">{{ $tender->title }}</span>@endif
                                </td>
                                <td class="px-3 py-3 break-words">{{ $tender->company?->displayName() }}<span class="block text-xs text-ink-soft">{{ collect([$tender->company?->tax_id ? __('tenders_ui.list.stir', ['tin' => $tender->company->tax_id]) : null, $tender->platform])->filter()->implode(' · ') }}</span></td>
                                <td class="px-3 py-3">
                                    <span class="tabular-nums">{{ $view::moment($tender->deadline_at) }}</span>
                                    @if ($deadlineFlag)
                                        <span class="mt-1 block"><x-crm.badge :tone="$deadlineFlag[1]">{{ $deadlineFlag[0] }}</x-crm.badge></span>
                                    @elseif ($tender->status === \App\Enums\TenderStatus::Submitted)
                                        <span class="block text-xs text-ink-soft">{{ __('tenders_ui.list.submitted_on', ['date' => ($this->submittedAt[$tender->id] ?? $tender->updated_at)?->format('d.m')]) }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right font-semibold tabular-nums">@if ($tender->amount !== null)<x-crm.money :amount="$tender->amount" :currency="false" />@else<span class="font-normal text-ink-soft">—</span>@endif</td>
                                <td class="px-3 py-3">
                                    @if ($tender->offer)
                                        <span class="font-mono text-[12.5px] break-all">{{ $tender->offer->number }}</span>
                                        @if ($offerOpen)<span class="mt-0.5 block"><x-crm.badge :tone="$tender->offer->status->tone()">{{ $tender->offer->status->label() }}</x-crm.badge></span>@endif
                                        @if ($order && $offerOpen)<span class="mt-0.5 block font-mono text-[11.5px] text-ink-soft">{{ $order->number }}</span>@endif
                                    @else
                                        <span class="text-ink-soft">—</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3 break-words">{{ $tender->manager?->name ?? '—' }}</td>
                                <td class="px-3 py-3"><div class="flex flex-wrap gap-1">
                                    <x-crm.badge :tone="$tender->status->tone()">{{ $tender->status->label() }}</x-crm.badge>
                                    @foreach ($rowFlags($tender) as [$flagLabel, $flagTone])<x-crm.badge :tone="$flagTone">{{ $flagLabel }}</x-crm.badge>@endforeach
                                </div></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->tenders->firstItem() ?? 0, 'to' => $this->tenders->lastItem() ?? 0, 'total' => $this->tenders->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->tenders->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->tenders->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>

    {{-- Quick view (D5): facts + Ochish only; every command has a guarded dialog on the page. --}}
    @if ($tender = $this->selectedTender)
        @php($deadlineFlag = $view::deadlineFlag($tender))
        @php($offer = $tender->offer)
        @php($offerOpen = $offer && ! $offer->trashed() && $offer->isVisibleTo(auth()->user()))
        @php($next = $view::nextStep($tender, $offer, $quick['accepted']))
        <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $tender->id }}" data-quick-view
             x-data="{ close() { const id = @js((string) $tender->id); $wire.closeTender().then(() => [...document.querySelectorAll(`[data-tender-link='${id}']`)].find((link) => link.offsetParent !== null)?.focus({ preventScroll: true })); } }"
             x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
             x-on:keydown.escape.window="if (! $store.confirm.open) { close() }">
            <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
            <aside role="dialog" aria-modal="true" aria-labelledby="quick-view-title" x-trap.inert.noscroll="true"
                   class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[440px] sm:border-l sm:border-line">
                <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
                    <div class="min-w-0 flex-1">
                        <h2 id="quick-view-title" x-ref="heading" tabindex="-1" @class(['text-lg leading-tight font-bold [overflow-wrap:anywhere] outline-none', 'font-mono' => filled($tender->external_ref)])>{{ $tender->key() }}</h2>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5"><x-crm.badge :tone="$tender->status->tone()">{{ $tender->status->label() }}</x-crm.badge></div>
                    </div>
                    <a href="{{ route('crm.tenders.show', $tender) }}" class="inline-flex min-h-11 flex-none items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-action="open-full-page">{{ __('tenders_ui.page.open') }}</a>
                    <button type="button" x-on:click="close()" class="-mr-1 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-9" aria-label="{{ __('crm.offer_ui.close_quick_view') }}">
                        <x-crm.icon name="close" :size="18" />
                    </button>
                </div>

                <div class="flex flex-col gap-3 px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                    @if (filled($tender->external_ref))<p class="text-[15px] leading-snug font-bold break-words">{{ $tender->title }}</p>@endif
                    <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5" data-quick-facts>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.client') }}</dt>
                        <dd class="break-words">
                            @if ($tender->company && auth()->user()->can('view', $tender->company))
                                <a href="{{ route('crm.clients.show', $tender->company) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0">{{ $tender->company->displayName() }}</a>
                            @else
                                {{ $tender->company?->displayName() }}
                            @endif
                            @if ($tender->company?->tax_id)<span class="block text-[12.5px] text-ink-soft">{{ __('tenders_ui.list.stir', ['tin' => $tender->company->tax_id]) }}</span>@endif
                        </dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.platform') }}</dt>
                        <dd class="break-words">{{ collect([$tender->platform, filled($tender->external_ref) ? __('tenders_ui.offer_page.lot', ['lot' => $tender->external_ref]) : null])->filter()->implode(' · ') ?: '—' }}</dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.deadline') }}</dt>
                        <dd><b class="tabular-nums">{{ $view::moment($tender->deadline_at) }}</b> @if ($deadlineFlag)<x-crm.badge :tone="$deadlineFlag[1]">{{ $deadlineFlag[0] }}</x-crm.badge>@endif<span class="block text-[12.5px] text-ink-soft">{{ __('tenders_ui.fields.tashkent') }}</span></dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.amount_short') }}</dt>
                        <dd>@if ($tender->amount !== null)<x-crm.money :amount="$tender->amount" class="font-bold" /><span class="block text-[12.5px] text-ink-soft">{{ __('tenders_ui.fields.amount_sub') }}</span>@else — @endif</dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.offer') }}</dt>
                        <dd class="break-words">
                            @if ($offer === null)
                                {{ __('tenders_ui.offer.none_title') }}
                            @elseif ($offerOpen)
                                <a href="{{ route('crm.offers.show', $offer) }}" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0">{{ $offer->number }}</a>
                                <x-crm.badge :tone="$offer->status->tone()">{{ $offer->status->label() }}</x-crm.badge>
                                <span class="block text-[12.5px] text-ink-soft"><x-crm.money :amount="$offer->total" />@if ($offer->valid_until) · {{ __('tenders_ui.offer.valid', ['date' => $offer->valid_until->format('d.m.Y')]) }}@endif</span>
                            @else
                                <span class="font-mono">{{ $offer->number }}</span>
                            @endif
                        </dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.manager') }}</dt>
                        <dd>{{ $tender->manager?->name ?? '—' }}</dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.files') }}</dt>
                        <dd>{{ $tender->attachments_count }}</dd>
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.tasks') }}</dt>
                        <dd>{{ $quick['openTasks'] > 0 ? trans_choice('tasks_ui.count.badge', $quick['openTasks'], ['n' => $quick['openTasks']]) : '—' }}</dd>
                    </dl>
                    @if ($next)
                        <div class="rounded-[11px] border border-primary/20 bg-primary-light px-3 py-2.5 text-[13px] text-primary-dark" data-next-step><span class="font-bold">{{ __('tenders_ui.page.next') }}:</span> {{ $next }}</div>
                    @endif
                </div>
            </aside>
        </div>
    @endif
</div>
