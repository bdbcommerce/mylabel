{{-- /crm/investments/payouts (S12b spec §3.5) with the ?payout= quick view (the S11 invoice quick-view wrapper). --}}
@php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($user = auth()->user())
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
@php($money = fn ($amount) => \App\Services\Documents\OfferDocument::money($amount))
@php($fullNumbers = $user->hasAnyRole(config('crm.bank_numbers_visible_to', [])))
<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.investments') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('investments_ui.subnav.payouts') }}</h1>
    </div>
    @include('livewire.crm.investments.partials.subnav', ['current' => 'payouts'])
    @include('livewire.crm.investments.partials.alerts')

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5">
            <button type="button" wire:click="filterByStatus('')" class="{{ $chipClass($status === '') }}" aria-pressed="{{ $status === '' ? 'true' : 'false' }}">{{ __('investments_ui.list.all') }}</button>
            @foreach (\App\Enums\InvestmentPayoutStatus::cases() as $statusOption)
                <button type="button" wire:click="filterByStatus('{{ $statusOption->value }}')" wire:key="status-{{ $statusOption->value }}" class="{{ $chipClass($status === $statusOption->value) }}" aria-pressed="{{ $status === $statusOption->value ? 'true' : 'false' }}" data-chip="{{ $statusOption->value }}">{{ $statusOption->label() }}</button>
            @endforeach
            <select wire:model.live="type" aria-label="{{ __('investments_ui.payout.type') }}" class="min-h-11 rounded-[9px] border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]">
                <option value="">{{ __('investments_ui.payout.all_types') }}</option>
                @foreach (\App\Enums\InvestmentPayoutType::cases() as $typeOption)<option value="{{ $typeOption->value }}">{{ $typeOption->label() }}</option>@endforeach
            </select>
        </div>
        <ul class="divide-y divide-line">
            @forelse ($this->payouts as $payout)
                <li wire:key="payout-{{ $payout->id }}">
                    <a href="{{ route('crm.investments.payouts', ['payout' => $payout->id]) }}" wire:click.prevent="open('{{ $payout->id }}')" class="flex w-full flex-wrap items-center justify-between gap-2 px-3 py-3 text-left text-sm hover:bg-canvas sm:px-4.5" data-payout-row="{{ $payout->id }}">
                        <span class="min-w-0">
                            <span class="font-mono font-semibold text-primary">{{ $payout->number }}</span> · {{ $payout->agreement?->number }}
                            <span class="block text-[12.5px] text-ink-soft">{{ $payout->company?->displayName() }} · {{ $payout->type->label() }}</span>
                        </span>
                        <span class="text-right">
                            <b><x-crm.money :amount="$payout->net_amount" /></b>@if ((float) $payout->tax_withheld > 0)<span class="block text-[12px] text-ink-soft">{{ __('investments_ui.payout.gross') }} <x-crm.money :amount="$payout->amount" :currency="false" /></span>@endif
                            <span class="mt-0.5 block"><x-crm.badge :tone="$payout->status->tone()">{{ $payout->status->label() }}</x-crm.badge></span>
                        </span>
                    </a>
                </li>
            @empty
                <li class="px-4 py-12 text-center text-sm text-ink-soft" data-empty>{{ __('investments_ui.payout.empty') }}</li>
            @endforelse
        </ul>
        @include('livewire.crm.investments.partials.pager', ['page' => $this->payouts])
    </div>

    @if ($payout = $this->payout)
        @can('view', $payout)
            @php($snapshot = (array) $payout->bank_account_snapshot)
            @php($cancelledIn1c = $payout->status === \App\Enums\InvestmentPayoutStatus::Approved && $payout->statusHistory->contains(fn ($entry) => ($entry->meta['payment_cancelled_in_1c'] ?? false)))
            <div class="fixed inset-0 z-[55]" wire:key="quick-view-{{ $payout->id }}" data-quick-view
                 x-data="{
                     close() {
                         const id = @js($payout->id);
                         $wire.close().then(() => [...document.querySelectorAll(`[data-payout-row='${id}']`)].find((row) => row.offsetParent !== null)?.focus({ preventScroll: true }));
                     },
                 }"
                 x-init="$nextTick(() => $refs.heading.focus({ preventScroll: true }))"
                 x-on:keydown.escape.window="if (! $store.confirm.open) { close() }">
                <div class="absolute inset-0 bg-ink/40" x-on:click="close()" aria-hidden="true"></div>
                <aside role="dialog" aria-modal="true" aria-labelledby="payout-title" x-trap.inert.noscroll="true"
                       class="absolute inset-y-0 right-0 flex w-full flex-col overflow-y-auto overscroll-contain bg-white pt-[env(safe-area-inset-top)] pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:w-[440px] sm:border-l sm:border-line">
                    <div class="sticky top-0 z-10 flex items-start gap-2 border-b border-line bg-white px-4 py-3 sm:px-4.5">
                        <div class="min-w-0 flex-1">
                            <h2 id="payout-title" x-ref="heading" tabindex="-1" class="text-lg leading-tight font-bold outline-none"><span class="font-mono">{{ $payout->number }}</span> · {{ $payout->type->label() }}</h2>
                            <div class="mt-1.5 flex flex-wrap gap-1.5">
                                <x-crm.badge :tone="$payout->status->tone()">{{ $payout->status->label() }}</x-crm.badge>
                                @if ($cancelledIn1c)<x-crm.badge tone="bad" data-cancelled-in-1c>{{ __('investments_ui.payout.cancelled_in_1c') }}</x-crm.badge>@endif
                            </div>
                        </div>
                        <button type="button" x-on:click="close()" class="flex size-11 cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg sm:size-9" aria-label="{{ __('crm.confirm.close') }}" data-action="close-quick-view"><x-crm.icon name="close" :size="18" /></button>
                    </div>
                    <div class="grid gap-3 px-4 py-4 text-sm sm:px-4.5">
                        @if ($payout->status === \App\Enums\InvestmentPayoutStatus::Paid && (float) $payout->paid_amount < (float) $payout->net_amount)
                            <p class="rounded-[9px] bg-warn-bg px-3 py-2 text-[13px] text-warn-fg">{{ __('investments_ui.payout.partly', ['amount' => $money((float) $payout->net_amount - (float) $payout->paid_amount)]) }}</p>
                        @endif
                        <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2">
                            <dt class="text-ink-soft">{{ __('investments_ui.fields.agreement') }}</dt><dd><a href="{{ route('crm.investments.show', $payout->investment_agreement_id) }}" class="font-mono text-primary hover:underline">{{ $payout->agreement?->number }}</a></dd>
                            <dt class="text-ink-soft">{{ __('investments_ui.fields.investor') }}</dt><dd>{{ $payout->company?->displayName() }}</dd>
                            <dt class="text-ink-soft">{{ __('investments_ui.payout.amount') }}</dt><dd><x-crm.money :amount="$payout->amount" /></dd>
                            <dt class="text-ink-soft">{{ __('investments_ui.payout.tax') }}</dt><dd><x-crm.money :amount="$payout->tax_withheld" /></dd>
                            <dt class="text-ink-soft">{{ __('investments_ui.payout.net') }}</dt><dd class="font-semibold"><x-crm.money :amount="$payout->net_amount" /></dd>
                            <dt class="text-ink-soft">{{ __('investments_ui.payout.account') }}</dt>
                            <dd class="break-words">{{ $snapshot['holder'] ?? '—' }}<span class="block">{{ $snapshot['bank_name'] ?? '' }} · <span class="font-mono">{{ $fullNumbers ? ($snapshot['account_number'] ?? '—') : \App\Services\Companies\BankAccounts::mask($snapshot['account_number'] ?? null) }}</span></span></dd>
                            <dt class="text-ink-soft">{{ __('investments_ui.payout.payment') }}</dt>
                            <dd>@if ($payout->payment)<a href="{{ route('crm.payments.show', $payout->payment) }}" class="font-mono text-primary hover:underline">{{ $payout->payment->number }}</a> · <x-crm.money :amount="$payout->paid_amount" />@else — @endif</dd>
                            <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt><dd>{{ $payout->created_at?->translatedFormat('j M Y') }} · {{ $payout->creator?->name ?? '—' }}</dd>
                        </dl>
                        @if ($payout->status === \App\Enums\InvestmentPayoutStatus::Approved)<p class="text-[12.5px] text-ink-soft">{{ __('investments_ui.payout.paid_by_1c') }}</p>@endif
                        <div class="grid gap-2">
                            @can('decide', $payout)
                                @if ($user->can('approve', $payout))
                                    <button type="button" data-action="approve-payout" class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark sm:min-h-10 sm:text-[13px]"
                                            x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.payout.approve')) }}, body: {{ $js(__('investments_ui.payout.approve_body')) }}, confirm: {{ $js(__('investments_ui.payout.approve')) }}, summary: {{ $js([[__('investments_ui.payout.amount'), $money($payout->amount)], [__('investments_ui.payout.tax'), $money($payout->tax_withheld)], [__('investments_ui.payout.net'), $money($payout->net_amount)], [__('investments_ui.payout.account'), trim(($snapshot['bank_name'] ?? '').' '.\App\Services\Companies\BankAccounts::mask($snapshot['account_number'] ?? null))]]) }}, action: () => $wire.approve() })">{{ __('investments_ui.payout.approve') }}…</button>
                                @else
                                    <button type="button" disabled class="inline-flex min-h-11 items-center justify-center rounded-[9px] bg-primary px-4 font-semibold text-white opacity-60 sm:min-h-10 sm:text-[13px]" data-action="approve-payout">{{ __('investments_ui.payout.approve') }}…</button>
                                    <p class="text-[12.5px] text-ink-soft">{{ __('investments_ui.payout.own_hint') }}</p>
                                @endif
                            @endcan
                            @can('linkPayment', $payout)
                                @php($options = $this->linkablePayments->map(fn ($payment) => ['value' => $payment->id, 'label' => $payment->number.' · '.$money($payment->amount).' · '.$payment->paid_at?->format('d.m.Y')])->values())
                                <button type="button" data-action="link-payment" @disabled($options->isEmpty()) class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-line px-4 font-semibold hover:bg-muted-bg disabled:opacity-50 sm:min-h-10 sm:text-[13px]"
                                        x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.payout.link')) }}, body: {{ $js(__('investments_ui.payout.link_body')) }}, confirm: {{ $js(__('investments_ui.payout.link')) }}, selects: [{ name: 'payment', label: {{ $js(__('investments_ui.payout.payment')) }}, value: {{ $js($options->first()['value'] ?? '') }}, options: {{ $js($options) }} }], action: (input) => $wire.linkPayment(input.selects.payment) })">{{ __('investments_ui.payout.link') }}…</button>
                                @if ($options->isEmpty())<p class="text-[12.5px] text-ink-soft">{{ __('investments_ui.payout.no_payments') }}</p>@endif
                            @endcan
                            @can('cancel', $payout)
                                <button type="button" data-action="cancel-payout" class="inline-flex min-h-11 cursor-pointer items-center justify-center rounded-[9px] border border-red-200 px-4 font-semibold text-red-600 hover:bg-bad-bg sm:min-h-10 sm:text-[13px]"
                                        x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.payout.cancel')) }}, body: '', tone: 'danger', confirm: {{ $js(__('investments_ui.payout.cancel')) }}, reason: 'required', reasonLabel: {{ $js(__('crm.confirm.reason')) }}, action: (input) => $wire.cancel(input.reason) })">{{ __('investments_ui.payout.cancel') }}…</button>
                            @endcan
                        </div>
                        <div>
                            <h3 class="mb-1 text-[13px] font-bold">{{ __('crm.documents.history') }}</h3>
                            <x-crm.status-timeline :history="$payout->statusHistory" :statuses="\App\Enums\InvestmentPayoutStatus::class" />
                        </div>
                    </div>
                </aside>
            </div>
        @endcan
    @endif
</div>
