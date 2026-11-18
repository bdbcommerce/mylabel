{{-- The Investor tab (S12b spec §3.6): tiles → agreements by chain (newest first, renewals indented) → payouts → held payments. --}}
@php($tile = 'rounded-[12px] border border-line bg-white px-4 py-3')
<div class="grid gap-4" data-investor-tab>
    <div class="grid gap-3 sm:grid-cols-4">
        <div class="{{ $tile }}"><div class="text-[12.5px] text-ink-soft">{{ __('investments_ui.principal.contributed') }}</div><div class="text-[17px] font-bold"><x-crm.money :amount="$investor['contributed']" /></div></div>
        <div class="{{ $tile }}"><div class="text-[12.5px] text-ink-soft">{{ __('investments_ui.company.principal_left') }}</div><div class="text-[17px] font-bold"><x-crm.money :amount="$investor['tied'] + $investor['free']" /></div>
            <div class="text-[12px] text-ink-soft">{{ __('investments_ui.principal.tied') }} <x-crm.money :amount="$investor['tied']" :currency="false" /> · {{ __('investments_ui.principal.free') }} <x-crm.money :amount="$investor['free']" :currency="false" /></div></div>
        <div class="{{ $tile }}"><div class="text-[12.5px] text-ink-soft">{{ __('investments_ui.company.profit_paid') }}</div><div class="text-[17px] font-bold"><x-crm.money :amount="$investor['paidProfit']" /></div></div>
        <div class="{{ $tile }}"><div class="text-[12.5px] text-ink-soft">{{ __('investments_ui.show.loss_balance') }}</div>
            @foreach ($investor['loss'] as $chainNumber => $amount)<div class="text-[15px] font-bold"><span class="font-mono text-[12px] font-normal text-ink-soft">{{ $chainNumber }}</span> <x-crm.money :amount="$amount" /></div>@endforeach</div>
    </div>

    @can('create', \App\Models\InvestmentAgreement::class)
        <div>
            <button type="button" wire:click="newInvestmentAgreement" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]" data-action="new-agreement">+ {{ __('investments_ui.create.button') }}</button>
            @error('investor')<p class="mt-2 rounded-[9px] bg-bad-bg px-3 py-2 text-[13px] text-bad-fg" role="alert">{{ $message }}</p>@enderror
        </div>
    @endcan

    <section class="overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('investments_ui.list.title') }}</h2></div>
        @forelse ($investor['chains'] as $chain)
            <ul class="border-b border-line py-1 last:border-b-0">
                @foreach ($chain as $agreement)
                    @php($badge = $agreement->badge())
                    <li @class(['flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm sm:px-4.5', 'pl-8 sm:pl-9' => ! $loop->first])>
                        <a href="{{ route('crm.investments.show', $agreement) }}" class="font-mono font-semibold text-primary hover:underline">{{ $agreement->number }}</a>
                        <span class="text-ink-soft">{{ $agreement->starts_on?->translatedFormat('j M Y') }} – {{ $agreement->ends_on?->translatedFormat('j M Y') }}</span>
                        <x-crm.badge :tone="$badge['tone']">{{ $badge['label'] }}</x-crm.badge>
                    </li>
                @endforeach
            </ul>
        @empty
            <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.list.empty') }}</p>
        @endforelse
    </section>

    <section class="overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('investments_ui.show.payouts') }}</h2></div>
        @forelse ($investor['payouts'] as $payout)
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5">
                <a href="{{ route('crm.investments.payouts', ['payout' => $payout->id]) }}" class="font-mono text-primary hover:underline">{{ $payout->number }}</a>
                <span>{{ $payout->type->label() }} · <x-crm.money :amount="$payout->net_amount" /></span>
                <x-crm.badge :tone="$payout->status->tone()">{{ $payout->status->label() }}</x-crm.badge>
            </div>
        @empty
            <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.show.no_payouts') }}</p>
        @endforelse
    </section>

    @if ($investor['held']->isNotEmpty())
        <section class="overflow-hidden rounded-[14px] border border-amber-200 bg-white" data-held-payments>
            <div class="border-b border-line px-4 py-3.5 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('crm.payment_flags.investor_payment') }}</h2></div>
            @foreach ($investor['held'] as $payment)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5">
                    <a href="{{ route('crm.payments.show', $payment) }}" class="font-mono text-primary hover:underline">{{ $payment->number }}</a>
                    <span>{{ $payment->paid_at?->translatedFormat('j M Y') }}</span>
                    <x-crm.money :amount="$payment->amount" />
                </div>
            @endforeach
        </section>
    @endif
</div>
