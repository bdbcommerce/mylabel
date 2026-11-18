{{-- /crm/investments/carry-items (S12b spec §3.4). --}}
@php($chipClass = fn (bool $active, bool $dashed = false) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($dashed ? ' border-dashed' : '').($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($user = auth()->user())
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
@php($reasons = collect(\App\Enums\InvestmentWriteoffReason::cases())->reject(fn ($reason) => $reason === \App\Enums\InvestmentWriteoffReason::AgreedTakeover)->map(fn ($reason) => ['value' => $reason->value, 'label' => $reason->label()])->values())
@php($kindTone = fn ($kind) => match ($kind) { \App\Enums\InvestmentCarryKind::PendingSale => 'bg-warn-bg text-warn-fg', \App\Enums\InvestmentCarryKind::Adjustment => 'bg-info-bg text-info-fg', default => 'bg-muted-bg text-muted-fg' })
@php($filtered = $chip !== '' || $kind !== '' || $agreementFilter !== '' || \App\Services\Search\SearchTerm::isLongEnough($search))
<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.investments') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('investments_ui.subnav.carry') }}</h1>
    </div>
    @include('livewire.crm.investments.partials.subnav', ['current' => 'carry'])
    @include('livewire.crm.investments.partials.alerts')

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <input wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('investments_ui.carry.search') }}" aria-label="{{ __('investments_ui.carry.search') }}"
                       class="min-h-11 w-full rounded-[9px] border border-line bg-canvas px-3 text-base outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
            </div>
            <select wire:model.live="kind" aria-label="{{ __('investments_ui.carry.kind') }}" class="min-h-11 rounded-[9px] border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]">
                <option value="">{{ __('investments_ui.carry.all_kinds') }}</option>
                @foreach (\App\Enums\InvestmentCarryKind::cases() as $kindOption)<option value="{{ $kindOption->value }}">{{ $kindOption->label() }}</option>@endforeach
            </select>
            <select wire:model.live="agreementFilter" aria-label="{{ __('investments_ui.fields.agreement') }}" class="min-h-11 rounded-[9px] border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]" data-agreement-filter>
                <option value="">{{ __('investments_ui.carry.all_agreements') }}</option>
                @foreach ($this->agreements as $agreementOption)<option value="{{ $agreementOption->id }}">{{ $agreementOption->number }} · {{ $agreementOption->company?->displayName() }}</option>@endforeach
            </select>
            <div class="flex flex-wrap gap-2">
                @foreach (\App\Livewire\Crm\Investments\CarryItems::CHIPS as $chipOption)
                    <button type="button" wire:click="filterBy('{{ $chipOption }}')" wire:key="chip-{{ $chipOption }}" class="{{ $chipClass($chip === $chipOption, in_array($chipOption, ['aged', 'proposed'], true)) }}" aria-pressed="{{ $chip === $chipOption ? 'true' : 'false' }}" data-chip="{{ $chipOption }}">{{ __("investments_ui.carry.chips.{$chipOption}") }} · {{ $this->counts[$chipOption] }}</button>
                @endforeach
            </div>
        </div>

        <ul class="divide-y divide-line">
            @forelse ($this->items as $item)
                @php($pending = $item->writeoffs->first(fn ($writeoff) => $writeoff->approved_at === null && $writeoff->rejected_at === null))
                @php($open = $item->status === \App\Enums\InvestmentCarryStatus::Open)
                @php($agedUnsold = $open && $item->kind === \App\Enums\InvestmentCarryKind::Unsold && $item->received_at?->lt(now()->subMonthsNoOverflow(\App\Models\InvestmentCarryItem::AGED_UNSOLD_MONTHS)))
                @php($overdueDays = $item->kind === \App\Enums\InvestmentCarryKind::PendingSale && $item->clientInvoice?->due_date && $item->clientInvoice->due_date->lt(today()) ? (int) $item->clientInvoice->due_date->diffInDays(today()) : null)
                <li class="flex flex-wrap items-start justify-between gap-3 px-3 py-3 text-sm sm:px-4.5" wire:key="item-{{ $item->id }}" data-carry-item="{{ $item->id }}">
                    <div class="min-w-0 flex-1">
                        <span class="mr-1 rounded px-1.5 py-0.5 text-[11.5px] font-semibold {{ $kindTone($item->kind) }}">{{ $item->kind->label() }}</span>
                        <b class="break-words">{{ $item->product?->name }}</b>
                        <dl class="mt-0.5 flex flex-wrap gap-x-3 text-[12.5px] text-ink-soft">
                            <div><dt class="inline">{{ __('investments_ui.carry.qty') }}:</dt> <dd class="inline">{{ rtrim(rtrim(number_format((float) $item->qty, 3, ',', ' '), '0'), ',') }} × <x-crm.money :amount="$item->landed_unit_cost" :currency="false" /></dd></div>
                            <div><dt class="inline">{{ __('investments_ui.columns.fraction') }}:</dt> <dd class="inline">{{ number_format((float) $item->funded_fraction * 100, 1, ',', '') }}%</dd></div>
                            <div><dt class="inline">{{ __('investments_ui.fields.agreement') }}:</dt> <dd class="inline">{{ $item->fromAgreement?->number }} → {{ $item->toAgreement?->number ?? __('investments_ui.carry.run_off') }}</dd></div>
                            @if ($overdueDays !== null)
                                <div><dt class="inline">{{ __('investments_ui.carry.age_label') }}:</dt> <dd class="inline">{{ __('investments_ui.carry.overdue_days', ['days' => $overdueDays]) }}</dd></div>
                            @elseif ($item->received_at)
                                <div><dt class="inline">{{ __('investments_ui.carry.age_label') }}:</dt> <dd class="inline">{{ __('investments_ui.carry.age', ['months' => (int) $item->received_at->diffInMonths(now())]) }}</dd></div>
                            @endif
                        </dl>
                        <div class="mt-1 flex flex-wrap gap-1">
                            <x-crm.badge :tone="match ($item->status) { \App\Enums\InvestmentCarryStatus::Open => 'info', \App\Enums\InvestmentCarryStatus::Recognised => 'ok', \App\Enums\InvestmentCarryStatus::WrittenOff => 'bad', default => 'muted' }">{{ $item->status->label() }}</x-crm.badge>
                            @if ($agedUnsold || ($open && $overdueDays !== null && $overdueDays > \App\Models\InvestmentCarryItem::AGED_OVERDUE_DAYS))<x-crm.badge tone="warn">{{ __('investments_ui.carry.aged') }}</x-crm.badge>@endif
                            @if ($pending)<x-crm.badge tone="warn" data-pending-writeoff>{{ __('investments_ui.carry.proposed', ['reason' => $pending->reason->label()]) }}</x-crm.badge>@endif
                        </div>
                        @if ($pending)
                            @php($doc = \App\Services\Investments\InvestmentFiles::fileOf($pending))
                            @if ($doc)<a href="{{ route('crm.investments.files.show', $doc->id) }}" class="mt-1 inline-block text-[12.5px] text-primary hover:underline">{{ $doc->original_name }}</a>@endif
                            @can('attachDocument', $pending)
                                <form wire:submit="saveDocument({{ $pending->id }})" class="mt-1.5 flex flex-wrap items-center gap-2" data-document-form="{{ $pending->id }}">
                                    <input type="file" wire:model="documents.{{ $pending->id }}" accept="application/pdf,image/jpeg,image/png" class="text-[12.5px]" aria-label="{{ __('investments_ui.carry.document') }}">
                                    @if (($documents[$pending->id] ?? null) instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile)<span class="text-[12.5px] text-ink-soft">{{ $documents[$pending->id]->getClientOriginalName() }}</span>@endif
                                    <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-8">{{ __('investments_ui.actions.upload') }}</button>
                                    @error("documents.{$pending->id}")<span class="w-full text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
                                </form>
                            @endcan
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="text-right text-[12.5px] text-ink-soft">{{ __('investments_ui.carry.tied') }}<b class="block text-sm text-ink"><x-crm.money :amount="(float) $item->cost_total * (float) $item->funded_fraction" /></b></span>
                        @php($canPropose = $user->can('proposeWriteoff', $item) && ! $pending)
                        @php($canDecide = $pending && $user->can('reject', $pending))
                        @if ($canPropose || $canDecide)
                            <x-crm.row-menu :label="__('investments_ui.carry.actions')">
                                @if ($canPropose)
                                    <x-crm.row-menu-item data-action="propose"
                                        x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.carry.propose')) }}, body: {{ $js(__('investments_ui.carry.propose_body')) }}, confirm: {{ $js(__('investments_ui.carry.propose')) }}, reason: 'optional', reasonLabel: {{ $js(__('investments_ui.carry.reason_text')) }}, selects: [{ name: 'reason', label: {{ $js(__('investments_ui.carry.reason')) }}, value: 'dead_stock', options: {{ $js($reasons) }} }], action: (input) => $wire.propose({{ $item->id }}, input.selects.reason, input.reason) })">{{ __('investments_ui.carry.propose') }}…</x-crm.row-menu-item>
                                @endif
                                @if ($canDecide)
                                    @if ($user->can('approve', $pending))
                                        <x-crm.row-menu-item data-action="approve-writeoff"
                                            x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.carry.approve')) }}, body: {{ $js(__('investments_ui.carry.approve_body')) }}, confirm: {{ $js(__('investments_ui.carry.approve')) }}, action: () => $wire.approveWriteoff({{ $pending->id }}) })">{{ __('investments_ui.carry.approve') }}…</x-crm.row-menu-item>
                                    @else
                                        <x-crm.row-menu-item data-action="approve-writeoff" disabled aria-disabled="true" title="{{ __('investments_ui.carry.own_hint') }}">{{ __('investments_ui.carry.approve') }} · {{ __('investments_ui.carry.own_hint') }}</x-crm.row-menu-item>
                                    @endif
                                    <x-crm.row-menu-item danger data-action="reject-writeoff"
                                        x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.carry.reject')) }}, body: '', confirm: {{ $js(__('investments_ui.carry.reject')) }}, tone: 'danger', reason: 'required', reasonLabel: {{ $js(__('investments_ui.actions.comment')) }}, action: (input) => $wire.rejectWriteoff({{ $pending->id }}, input.reason) })">{{ __('investments_ui.carry.reject') }}…</x-crm.row-menu-item>
                                @endif
                            </x-crm.row-menu>
                        @endif
                    </div>
                </li>
            @empty
                <li class="px-4 py-12 text-center text-sm" data-empty>
                    <p class="font-semibold">{{ $filtered ? __('investments_ui.list.no_match') : __('investments_ui.carry.empty') }}</p>
                    @if ($filtered)<button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" data-action="clear-filters">{{ __('investments_ui.list.clear_filters') }}</button>@endif
                </li>
            @endforelse
        </ul>
        @include('livewire.crm.investments.partials.pager', ['page' => $this->items])
    </div>
</div>
