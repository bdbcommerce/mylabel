{{--
    Customers / suppliers list (S8 spec §2, screens 1-2): toolbar (search, single-choice chips with counts, price type /
    manager / sort on customers), table from 56rem and cards below, 25 per page. Take on unassigned rows for sales managers.
--}}
@php($suppliers = $this->isSuppliers())
@php($counts = $this->counts)
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($chips = array_merge(['' => ['all', $counts['total'] ?? 0]], collect($this->filters())->mapWithKeys(fn ($chip) => [$chip => [$chip, $counts[$chip] ?? 0]])->all()))
@php($selectClass = 'min-h-11 cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.sales') }} / {{ $title }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ $title }}</h1>
        </div>
        @if ($canCreate)
            <a href="{{ route('crm.clients.create', $suppliers ? ['as' => 'supplier'] : []) }}" data-action="new-company"
               class="inline-flex min-h-11 w-full items-center justify-center gap-1.5 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-0 sm:w-auto sm:py-2 sm:text-[13px]">
                + {{ $suppliers ? __('companies.list.new_supplier') : __('companies.list.new_company') }}
            </a>
        @endif
    </div>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>
    @endif
    @if ($oneCConflict)
        {{-- User 2026-12-07: the companies the 1C import couldn't link by STIR (the Telegram notice links here). --}}
        <div class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="status" data-one-c-conflict>
            <span>{{ __('companies.list.one_c_conflict') }}</span>
            <button type="button" wire:click="$set('oneCConflict', false)" class="inline-flex min-h-11 cursor-pointer items-center font-semibold underline sm:min-h-0">{{ __('companies.list.one_c_conflict_clear') }}</button>
        </div>
    @endif
    @if ($takeError)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-take-error>{{ $takeError }}</div>
    @endif

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('companies.list.search') }}"
                           aria-label="{{ __('companies.list.search') }}" aria-describedby="companies-search-hint"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p id="companies-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort]) data-min-chars>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>

            <div class="flex w-full flex-wrap gap-2 sm:w-auto" role="group" aria-label="{{ __('companies.list.show') }}">
                @foreach ($chips as $value => [$key, $count])
                    @php($pressed = ! $oneCConflict && $filter === $value)
                    <button type="button" wire:click="setFilter('{{ $value }}')" wire:key="chip-{{ $key }}" data-chip="{{ $key }}"
                            class="{{ $chipClass($pressed, in_array($key, ['pending', 'archived'], true)) }}" aria-pressed="{{ $pressed ? 'true' : 'false' }}">
                        {{-- While the 1C conflict filter is on, the chip counts (whole list) are hidden so they never contradict the rows. --}}
                        {{ __('companies.list.chips.'.$key) }}@unless ($oneCConflict) <span class="font-normal tabular-nums">{{ $count }}</span>@endunless
                    </button>
                @endforeach
                @if ($oneCConflict)
                    <button type="button" wire:click="$set('oneCConflict', false)" wire:key="chip-one-c-conflict" data-chip="one_c_conflict"
                            class="{{ $chipClass(true, true) }}" aria-pressed="true">{{ __('companies.list.one_c_conflict_chip') }}</button>
                @endif
                @include('livewire.crm.partials.sync-chips', ['for' => \App\Models\Company::class, 'only' => ['waiting']])
            </div>

            @unless ($suppliers)
                <div class="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto">
                    <select wire:model.live="priceType" aria-label="{{ __('companies.list.price_type') }}" class="{{ $selectClass }}" data-filter="price_type">
                        <option value="">{{ __('companies.list.any_price_type') }}</option>
                        @foreach ($this->priceTypes as $type)
                            <option value="{{ $type->id }}" wire:key="pt-{{ $type->id }}">{{ $type->name }}</option>
                        @endforeach
                    </select>
                    <select wire:model.live="manager" aria-label="{{ __('companies.list.manager') }}" class="{{ $selectClass }}" data-filter="manager">
                        <option value="">{{ __('companies.list.any_manager') }}</option>
                        <option value="none">{{ __('companies.list.unassigned') }}</option>
                        @foreach ($this->managers as $managerOption)
                            <option value="{{ $managerOption->id }}" wire:key="mgr-{{ $managerOption->id }}">{{ $managerOption->name }}</option>
                        @endforeach
                    </select>
                    <select wire:model.live="sort" aria-label="{{ __('companies.list.sort') }}" class="{{ $selectClass }} col-span-2" data-filter="sort">
                        <option value="">{{ __('companies.list.sort_name') }}</option>
                        <option value="recent">{{ __('companies.list.sort_recent') }}</option>
                    </select>
                </div>
            @endunless
        </div>

        @if ($this->companies->isEmpty())
            @if (\App\Services\Search\SearchTerm::isLongEnough($search))
                <div class="px-4 py-12 text-center" data-empty="search">
                    <p class="font-semibold">{{ __('companies.list.no_match', ['term' => $search]) }}</p>
                    <button type="button" wire:click="$set('search', '')" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('companies.list.clear_search') }}</button>
                </div>
            @elseif ($filter !== '' || $priceType !== '' || $manager !== '')
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('companies.list.empty_chip.'.($filter ?: 'all')) }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('orders.list.clear_filters') }}</button>
                </div>
            @else
                <div class="px-4 py-12 text-center" data-empty="none">
                    <x-crm.icon :name="$suppliers ? 'truck' : 'customers'" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ $suppliers ? __('companies.list.empty_suppliers') : __('companies.list.empty_customers') }}</p>
                    @if ($canCreate)
                        <a href="{{ route('crm.clients.create', $suppliers ? ['as' => 'supplier'] : []) }}" class="mt-3 inline-flex min-h-11 items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">+ {{ $suppliers ? __('companies.list.new_supplier') : __('companies.list.new_company') }}</a>
                    @endif
                </div>
            @endif
        @else
            @php($cardLink = fn ($company) => route('crm.clients.show', array_filter(['company' => $company->id, 'from' => $suppliers ? 'suppliers' : null])))
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->companies as $company)
                    <li wire:key="company-card-{{ $company->id }}" class="flex items-start gap-3 px-3 py-3.5" data-company-row="{{ $company->id }}">
                        <div class="min-w-0 flex-1">
                            <a href="{{ $cardLink($company) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline" data-card-link>{{ $company->displayName() }}</a>
                            @if ($company->short_name)<div class="truncate text-[13px] text-ink-soft">{{ $company->legal_name }}</div>@endif
                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-[13px] text-ink-soft">
                                @include('livewire.crm.clients.partials.flags', ['company' => $company])
                                <span class="font-mono">{{ $company->is_foreign ? $company->country.' · '.$company->foreign_registration_no : ($company->tax_id ?? '—') }}</span>
                                @unless ($suppliers)
                                    <span>· {{ $company->priceType?->name ?? '—' }}</span>
                                    <span>· @include('livewire.crm.clients.partials.manager-cell', ['company' => $company])</span>
                                @endunless
                            </div>
                        </div>
                        @if (! $suppliers && $canTake && $company->manager_id === null && $company->isRegistrationApproved() && ! $company->trashed() && $company->is_client)
                            <button type="button" wire:click="take({{ $company->id }})" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-sm font-semibold text-primary hover:bg-muted-bg" data-action="take">{{ __('companies.manager.take') }}</button>
                        @endif
                    <div class="px-3 pb-2" data-sync-card-line><x-crm.sync-status :document="$company" /></div>
                    </li>
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto @4xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @foreach ($suppliers ? ['supplier', 'stir', 'contact', 'bank', 'purchase_orders'] : ['client', 'stir', 'price_type', 'manager', 'agreement'] as $column)
                                <th class="border-b border-line px-4.5 py-2.5 text-left text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase" wire:key="col-{{ $column }}">{{ __('companies.list.columns.'.$column) }}@if ($loop->first)<x-crm.sync-hint :for="\App\Models\Company::class" />@endif</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->companies as $company)
                            <tr wire:key="company-{{ $company->id }}" class="border-b border-line last:border-b-0 hover:bg-canvas" data-company-row="{{ $company->id }}">
                                <td class="max-w-80 px-4.5 py-3">
                                    <a href="{{ $cardLink($company) }}" class="font-semibold text-primary hover:underline">{{ $company->displayName() }}</a>
                                    @if ($company->short_name)<div class="truncate text-ink-soft">{{ $company->legal_name }}</div>@endif
                                    <div class="mt-1 flex flex-wrap gap-1">@include('livewire.crm.clients.partials.flags', ['company' => $company])</div>
                                <div class="mt-1" data-sync-cell><x-crm.sync-status :document="$company" compact /></div></td>
                                <td class="px-4.5 py-3 font-mono whitespace-nowrap">{{ $company->is_foreign ? $company->country.' · '.$company->foreign_registration_no : ($company->tax_id ?? '—') }}</td>
                                @if ($suppliers)
                                    <td class="px-4.5 py-3">{{ $company->defaultContact?->name ?? '—' }}@if ($company->defaultContact?->phone)<div class="text-ink-soft tabular-nums">+{{ $company->defaultContact->phone }}</div>@endif</td>
                                    @php($bank = $company->bankAccounts->first())
                                    <td class="px-4.5 py-3">{{ $bank ? $bank->bank_name : '—' }}@if ($bank)<div class="font-mono text-ink-soft">{{ \App\Services\Companies\BankAccounts::mask($bank->account_number) }} · {{ $bank->currency }}</div>@endif</td>
                                    <td class="px-4.5 py-3 text-ink-soft">{{ __('companies.list.from_s12') }}</td>
                                @else
                                    <td class="px-4.5 py-3 whitespace-nowrap">{{ $company->priceType?->name ?? '—' }}</td>
                                    <td class="px-4.5 py-3 whitespace-nowrap">
                                        @include('livewire.crm.clients.partials.manager-cell', ['company' => $company])
                                        @if ($canTake && $company->manager_id === null && $company->isRegistrationApproved() && ! $company->trashed() && $company->is_client)
                                            <button type="button" wire:click="take({{ $company->id }})" class="ml-2 inline-flex cursor-pointer items-center rounded-[7px] border border-line bg-white px-2 py-1 font-semibold text-primary hover:bg-muted-bg" data-action="take">{{ __('companies.manager.take') }}</button>
                                        @endif
                                    </td>
                                    <td class="px-4.5 py-3 whitespace-nowrap">
                                        @if ($agreement = $company->agreementInForce)
                                            <span class="font-mono">{{ $agreement->number }}</span>
                                            <div @class(['text-ink-soft', 'font-semibold text-warn-fg' => $agreement->valid_to->lte(today()->addDays(\App\Models\PriceAgreement::ENDING_SOON_DAYS))])>{{ __('agreements.until', ['date' => $agreement->valid_to->translatedFormat('j M Y')]) }}</div>
                                        @else
                                            <span class="text-ink-soft">—</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->companies->firstItem() ?? 0, 'to' => $this->companies->lastItem() ?? 0, 'total' => $this->companies->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->companies->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $this->companies->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]" aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
