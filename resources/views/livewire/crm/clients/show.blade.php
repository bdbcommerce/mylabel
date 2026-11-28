{{--
    Company card (S8 spec §4, screen 4): header with flags, facts and New offer / New order; a role line explaining
    view-only cases; tabs (role=tablist, ?tab=; a labelled Section select below 640px); one partial per tab.
--}}
@php($fromSuppliers = $from === 'suppliers' || ($from === '' && $company->is_supplier && ! $company->is_client))
@php($tabLabels = collect($tabs)->mapWithKeys(fn ($t) => [$t => __('companies.tabs.'.$t).match ($t) {
    'contacts' => ' ('.$this->contacts->where('link.status', \App\Enums\ContactStatus::Active)->count().')',
    'agreements' => ' ('.$this->agreements->count().')',
    default => '',
}])->all())
<div x-data x-on:crm-focus-field.window="$nextTick(() => setTimeout(() => document.getElementById($event.detail.id)?.focus(), 0))">
    <x-crm.unsaved-guard :dirty="$editing !== null" track-input
                         :title="__('companies.guard.title')" :body="__('companies.guard.body')"
                         :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />

    <nav class="mb-2 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <span>{{ __('crm.nav.groups.sales') }}</span>
        <span aria-hidden="true">/</span>
        @if ($fromSuppliers && auth()->user()->can('suppliers.view'))
            <a href="{{ route('crm.suppliers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.suppliers') }}</a>
        @elseif (auth()->user()->can('customers.view'))
            <a href="{{ route('crm.customers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.customers') }}</a>
        @elseif (auth()->user()->can('suppliers.view'))
            <a href="{{ route('crm.suppliers') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.suppliers') }}</a>
        @endif
        <span aria-hidden="true">/</span>
        <span>{{ $company->displayName() }}</span>
    </nav>

    @if (session('status'))
        <div class="mb-3 max-w-[1200px] rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    <div class="flex flex-wrap items-start gap-3">
        <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-[22px] font-bold break-words">{{ $company->displayName() }}</h1>
                @include('livewire.crm.clients.partials.flags', ['company' => $company, 'suppliers' => $fromSuppliers])
                @if ($company->is_investor && auth()->user()->can('seeInvestor', $company))
                    <x-crm.badge tone="investment" data-investor-badge>{{ __('investments.investor') }}</x-crm.badge>
                @endif
            </div>
            <p class="mt-1 text-sm text-ink-soft" data-company-facts>
                {{ collect([
                    $company->legal_name,
                    $company->is_foreign ? $company->country.' · '.$company->foreign_registration_no : __('orders.client.tin').' '.($company->tax_id ?? '—'),
                    $company->external_1c_id ? __('companies.facts.one_c_id', ['id' => $company->external_1c_id]) : null,
                    $company->manager ? __('crm.offer_editor.manager', ['name' => $company->manager->name]) : null,
                ])->filter()->implode(' · ') }}
            </p>
        </div>
        {{-- S15 D24: the open tasks chip and "+ Vazifa" on every tab (the Vazifalar card lives on the Overview tab). --}}
        <div class="flex flex-wrap items-center gap-2" data-company-tasks>
            <x-crm.tasks-count :record="$company" mode="card" />
            @can('create', \App\Models\Task::class)
                <button type="button" data-add-task
                        x-on:click="if ({{ \Illuminate\Support\Js::from($tab) }} === 'overview') { $dispatch('crm-task-new') } else { $wire.setTab('overview').then(() => setTimeout(() => window.dispatchEvent(new CustomEvent('crm-task-new')), 120)) }"
                        class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('tasks_ui.new') }}</button>
            @endcan
        </div>
        @if ($can['client'] && ($can['newOffer'] || $can['newOrder']))
            <div class="flex w-full gap-2 sm:w-auto">
                @if ($can['newOffer'])
                    <a href="{{ route('crm.offers.create', ['company' => $company->id]) }}" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:flex-none sm:text-[13px]" data-action="new-offer">+ {{ __('companies.actions.new_offer') }}</a>
                @endif
                @if ($can['newOrder'])
                    <a href="{{ route('crm.orders.create', ['company' => $company->id]) }}" class="inline-flex min-h-11 flex-1 items-center justify-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:flex-none sm:text-[13px]" data-action="new-order">+ {{ __('companies.actions.new_order') }}</a>
                @endif
            </div>
        @endif
    </div>

    @php($roleLine = match (true) {
        $company->trashed() => __('companies.role_line.archived'),
        ! $company->isRegistrationApproved() => null,
        ! $can['update'] && $company->is_client && auth()->user()->can('customers.manage') && $company->manager_id !== null => __('companies.role_line.other_manager', ['name' => $company->manager?->name ?? '—']),
        ! $can['update'] => __('companies.role_line.view_only'),
        default => null,
    })
    @if ($roleLine)
        <p class="mt-2 text-[13px] text-ink-soft" data-role-line>{{ $roleLine }}</p>
    @endif

    @if (! $company->isRegistrationApproved())
        @php($pendingRegistration = $company->registration_status === \App\Enums\RegistrationStatus::Pending)
        <div @class(['mt-3 max-w-[1200px] rounded-[11px] border px-4 py-3 text-sm', 'border-amber-200 bg-warn-bg text-warn-fg' => $pendingRegistration, 'border-red-200 bg-bad-bg text-bad-fg' => ! $pendingRegistration]) role="note" data-registration-banner="{{ $company->registration_status->value }}">
            {{ $pendingRegistration ? __('crm.company_card.pending_banner') : __('crm.company_card.rejected_banner') }}
            @if (! $pendingRegistration && ($rejected = $company->registrations()->where('status', \App\Enums\RegistrationStatus::Rejected->value)->latest('id')->first()))
                <div class="mt-1" data-rejection-reason>
                    @if ($rejected->rejection_reason_code)<b>{{ $rejected->rejection_reason_code->label() }}.</b> @endif{{ $rejected->rejection_reason }}
                </div>
            @endif
        </div>
    @endif

    @if ($company->status === \App\Enums\CompanyStatus::Blocked)
        <div class="mt-3 flex max-w-[1200px] flex-wrap items-center gap-3 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="note" data-blocked-banner>
            <div class="min-w-0 flex-1">
                <b>{{ __('companies.status.blocked_banner') }}</b>
                <div>{{ __('companies.status.blocked_since', ['date' => $company->blocked_at?->translatedFormat('j M Y') ?? '—', 'name' => $company->blocker?->name ?? '—']) }}@if ($company->block_reason) · {{ $company->block_reason }}@endif</div>
            </div>
        </div>
    @endif

    @if ($conflict)
        <div class="mt-3 flex max-w-[1200px] flex-wrap items-center gap-3 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-conflict>
            <p class="min-w-0 flex-1">{{ __('companies.conflict.body', ['name' => $conflict['name'], 'time' => $conflict['at']]) }}</p>
            <button type="button" wire:click="reloadCard" x-on:click="window.crmLeaving = false" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold sm:min-h-9 sm:text-[13px]" data-action="reload-card">{{ __('companies.conflict.reload') }}</button>
        </div>
    @endif

    {{-- S11 Part C: the finance strip above the tabs, for Moliya viewers. --}}
    @if (in_array('finance', $tabs, true))
        <div class="max-w-[1200px]">@include('livewire.crm.clients.partials.finance-strip')</div>
    @endif

    {{-- Tabs: a tablist from 640px, a labelled select below. --}}
    <div class="mt-4 max-w-[1200px]">
        <div class="sm:hidden">
            <label for="cc-section" class="block text-sm font-semibold">{{ __('companies.tabs.section') }}</label>
            <select id="cc-section" wire:change="setTab($event.target.value)" class="mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base">
                @foreach ($tabs as $t)
                    <option value="{{ $t }}" @selected($tab === $t)>{{ $tabLabels[$t] }}</option>
                @endforeach
            </select>
        </div>
        <div class="hidden gap-1 border-b border-line sm:flex" role="tablist" aria-label="{{ __('companies.tabs.section') }}"
             x-data="{
                 {{-- S8 QA D1: move focus to the target tab first, then select that same tab (spec §11). --}}
                 go(where) {
                     const tabs = [...$el.querySelectorAll('[role=tab]')];
                     const current = tabs.indexOf(document.activeElement.closest('[role=tab]'));
                     const from = current < 0 ? tabs.findIndex((tab) => tab.getAttribute('aria-selected') === 'true') : current;
                     const index = where === 'first' ? 0 : where === 'last' ? tabs.length - 1 : (from + where + tabs.length) % tabs.length;
                     const target = tabs[index];
                     if (! target) { return; }
                     target.focus();
                     target.click();
                 },
             }" data-tab-keys
             x-on:keydown.right.prevent="go(1)" x-on:keydown.left.prevent="go(-1)" x-on:keydown.home.prevent="go('first')" x-on:keydown.end.prevent="go('last')">
            @foreach ($tabs as $t)
                <a href="{{ route('crm.clients.show', array_filter(['company' => $company->id, 'tab' => $t === 'overview' ? null : $t, 'from' => $from ?: null])) }}"
                   id="cc-tab-{{ $t }}" role="tab" aria-selected="{{ $tab === $t ? 'true' : 'false' }}" aria-controls="cc-panel" tabindex="{{ $tab === $t ? '0' : '-1' }}"
                   wire:click.prevent="setTab('{{ $t }}')" data-tab="{{ $t }}"
                   @class(['-mb-px inline-flex min-h-10 items-center border-b-2 px-3 text-[13.5px] font-semibold', 'border-primary text-primary' => $tab === $t, 'border-transparent text-ink-soft hover:text-ink' => $tab !== $t])>{{ $tabLabels[$t] }}</a>
            @endforeach
        </div>
    </div>

    <div id="cc-panel" role="tabpanel" aria-labelledby="cc-tab-{{ $tab }}" class="mt-4 max-w-[1200px]" wire:key="tab-{{ $tab }}">
        @include('livewire.crm.clients.tabs.'.$tab)
        @include('livewire.crm.refunds.partials.create-modal')
    </div>
</div>
