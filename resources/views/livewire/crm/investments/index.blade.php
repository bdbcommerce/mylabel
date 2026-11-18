{{-- /crm/investments (S12b spec §3.1): sub-nav, toolbar (search + chips; selects on phones), table (cards below 56rem). --}}
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($period = fn ($agreement) => $agreement->starts_on && $agreement->ends_on ? $agreement->starts_on->translatedFormat('j M Y').' – '.$agreement->ends_on->translatedFormat('j M Y') : '—')
<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.operations') }} / {{ __('crm.nav.investments') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('investments_ui.list.title') }}</h1>
    </div>
    @include('livewire.crm.investments.partials.subnav', ['current' => 'agreements'])
    @include('livewire.crm.investments.partials.alerts')

    @can('create', \App\Models\InvestmentAgreement::class)
        <form wire:submit="createAgreement" class="mb-4 flex flex-wrap items-end gap-2 rounded-[14px] border border-line bg-white px-4 py-3" data-new-agreement novalidate>
            <label class="min-w-0 flex-1 text-[13px] font-semibold sm:max-w-sm">{{ __('investments_ui.create.investor') }}
                <select wire:model="newInvestor" class="mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base font-normal sm:min-h-9 sm:text-[13px]" @error('newInvestor') aria-invalid="true" aria-describedby="new-investor-error" @enderror>
                    <option value="">—</option>
                    @foreach ($this->investors as $investor)
                        <option value="{{ $investor->id }}">{{ $investor->displayName() }} · {{ $investor->tax_id }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-action="create-agreement"><x-crm.icon name="plus" :size="15" /> {{ __('investments_ui.create.button') }}</button>
            @error('newInvestor')<p id="new-investor-error" class="w-full text-[12.5px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
        </form>
    @endcan

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft">
                    <x-crm.icon name="search" :size="14" />
                    <input wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('investments_ui.list.search') }}" aria-label="{{ __('investments_ui.list.search') }}"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>
            <select x-data x-on:change="const [kind, value] = $event.target.value.split(':'); kind === 'f' ? $wire.toggleQueue(value) : $wire.filterByStatus(value)"
                    aria-label="{{ __('crm.columns.status') }}" class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base outline-none sm:hidden">
                <option value="s:">{{ __('investments_ui.list.all') }}</option>
                @foreach (\App\Livewire\Crm\Investments\Index::STATES as $state)
                    <option value="s:{{ $state }}" @selected($status === $state)>{{ __("investments_ui.states.{$state}") }}</option>
                @endforeach
                @foreach ($queues as $queueOption)
                    <option value="f:{{ $queueOption }}" @selected($queue === $queueOption)>{{ __("investments_ui.queues.{$queueOption}") }} · {{ $this->queueCounts[$queueOption] }}</option>
                @endforeach
            </select>
            <div class="hidden sm:contents">
                <button type="button" wire:click="filterByStatus('')" class="{{ $chipClass($status === '' && $queue === '') }}" aria-pressed="{{ $status === '' && $queue === '' ? 'true' : 'false' }}">{{ __('investments_ui.list.all') }}</button>
                @foreach (\App\Livewire\Crm\Investments\Index::STATES as $state)
                    <button type="button" wire:click="filterByStatus('{{ $state }}')" wire:key="state-{{ $state }}" class="{{ $chipClass($status === $state) }}" aria-pressed="{{ $status === $state ? 'true' : 'false' }}" data-chip="{{ $state }}">{{ __("investments_ui.states.{$state}") }}</button>
                @endforeach
                @foreach ($queues as $queueOption)
                    <button type="button" wire:click="toggleQueue('{{ $queueOption }}')" wire:key="queue-{{ $queueOption }}" class="{{ $chipClass($queue === $queueOption, true) }}" aria-pressed="{{ $queue === $queueOption ? 'true' : 'false' }}" data-chip="{{ $queueOption }}">{{ __("investments_ui.queues.{$queueOption}") }} · {{ $this->queueCounts[$queueOption] }}</button>
                @endforeach
            </div>
        </div>

        @if ($this->agreements->isEmpty())
            <div class="px-4 py-12 text-center" data-empty>
                @if ($status !== '' || $queue !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
                    <p class="font-semibold">{{ __('investments_ui.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('investments_ui.list.clear_filters') }}</button>
                @else
                    <p class="font-semibold">{{ __('investments_ui.list.empty') }}</p>
                @endif
            </div>
        @else
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->agreements as $agreement)
                    @php($badge = $agreement->badge())
                    <li wire:key="agreement-card-{{ $agreement->id }}">
                        <a href="{{ route('crm.investments.show', $agreement) }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold text-primary">{{ $agreement->number }}</span>
                                    <x-crm.badge :tone="$badge['tone']">{{ $badge['label'] }}</x-crm.badge>
                                </div>
                                <div class="mt-0.5 truncate text-sm">{{ $agreement->company?->displayName() }}</div>
                                <div class="mt-1 flex flex-wrap justify-between gap-x-3 text-[13px] text-ink-soft"><span>{{ $period($agreement) }}</span><span>{{ __('investments_ui.columns.contributed') }}: <x-crm.money :amount="$agreement->contributed ?? 0" :currency="false" /></span></div>
                                <div class="mt-0.5 text-[12.5px] font-semibold text-ink-soft">@include('livewire.crm.investments.partials.next-step', ['agreement' => $agreement])</div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>
            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <colgroup><col class="w-[14%]"><col class="w-[17%]"><col class="w-[14%]"><col class="w-[6%]"><col class="w-[11%]"><col class="w-[11%]"><col class="w-[7%]"><col class="w-[9%]"><col class="w-[11%]"></colgroup>
                    <thead><tr>
                        @foreach (['number', 'investor', 'period', 'share', 'contributed', 'pool', 'fraction', 'status', 'next'] as $column)
                            <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => in_array($column, ['contributed', 'pool', 'fraction', 'share'], true)])>{{ __("investments_ui.columns.{$column}") }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($this->agreements as $agreement)
                            @php($badge = $agreement->badge())
                            @php($pool = $figures->poolCost($agreement))
                            <tr wire:key="agreement-{{ $agreement->id }}" class="border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3"><a href="{{ route('crm.investments.show', $agreement) }}" class="font-mono font-semibold text-primary hover:underline" data-agreement-link="{{ $agreement->id }}">{{ $agreement->number }}</a>@if ($agreement->paper_number)<div class="text-[12px] text-ink-soft">{{ $agreement->paper_number }}</div>@endif</td>
                                <td class="px-3 py-3 break-words">{{ $agreement->company?->displayName() }}</td>
                                <td class="px-3 py-3">{{ $period($agreement) }}</td>
                                <td class="px-3 py-3 text-right">{{ rtrim(rtrim(number_format((float) $agreement->profit_share_pct, 2, ',', ''), '0'), ',') }}%</td>
                                <td class="px-3 py-3 text-right font-semibold"><x-crm.money :amount="$agreement->contributed ?? 0" :currency="false" /></td>
                                <td class="px-3 py-3 text-right"><x-crm.money :amount="$pool" :currency="false" /></td>
                                <td class="px-3 py-3 text-right">{{ $pool > 0 ? number_format(min(1, (float) ($agreement->contributed ?? 0) / $pool) * 100, 1, ',', '').'%' : '—' }}</td>
                                <td class="px-3 py-3"><x-crm.badge :tone="$badge['tone']">{{ $badge['label'] }}</x-crm.badge></td>
                                <td class="px-3 py-3 text-[12.5px]">@include('livewire.crm.investments.partials.next-step', ['agreement' => $agreement])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @include('livewire.crm.investments.partials.pager', ['page' => $this->agreements])
    </div>
</div>
