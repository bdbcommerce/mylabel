{{--
    The company finance strip (S11 spec §3.7), above the tabs on every tab, for viewers of the Moliya tab: owed (A, with
    the overdue part), not yet invoiced (B), unallocated credit (D), exposure A + B − D against the limit (meter blue
    < 80 %, amber 80–100 %, red > 100 %; none without a limit), and whether a new order would be accepted now (the
    credit block's rules without an order: over the limit, a limit of 0, or any overdue invoice). Phones: 2×2 tiles.
--}}
@php($position = $this->creditPosition)
@php($money = \App\Services\Documents\OfferDocument::class)
@php($overLimit = $position['limit'] !== null && $position['exposure'] > $position['limit'])
@php($blocked = $overLimit || $position['overdue']->isNotEmpty())
@php($pct = $position['limit'] > 0 ? (int) min(100, round(max(0, $position['exposure']) / $position['limit'] * 100)) : null)
@php($tile = 'flex min-w-0 flex-col rounded-[11px] border px-3 py-2')
<section class="mt-3 mb-4 rounded-[14px] border border-line bg-white p-3 sm:p-3.5" aria-label="{{ __('companies.tabs.finance') }}" data-finance-strip>
    <div class="flex flex-wrap items-center gap-2 text-[12.5px]">
        @if ($blocked)
            <x-crm.badge tone="bad" data-strip-state="blocked">{{ __('credit.strip.blocked') }}</x-crm.badge>
            <span class="text-bad-fg">{{ collect([
                $position['overdue']->isNotEmpty() ? trans_choice('credit.strip.reason_overdue', $position['overdue']->count(), ['count' => $position['overdue']->count(), 'days' => trans_choice('invoices.due.overdue_days', $position['overdue']->max(fn ($invoice) => $invoice->overdueDays()), ['count' => $position['overdue']->max(fn ($invoice) => $invoice->overdueDays())])]) : null,
                $overLimit ? __('credit.strip.reason_limit') : null,
            ])->filter()->implode(' · ') }}</span>
        @else
            <x-crm.badge tone="ok" data-strip-state="ok">{{ __('credit.strip.ok') }}</x-crm.badge>
            @if ($position['limit'] === null)<span class="text-ink-soft">{{ __('credit.strip.no_limit') }}</span>@endif
        @endif
        @if ($tab !== 'finance')
            <button type="button" wire:click="setTab('finance')" class="ml-auto inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary hover:underline sm:min-h-0" data-action="open-finance">{{ __('credit.strip.open_finance') }}</button>
        @endif
    </div>
    <div class="mt-2.5 grid grid-cols-2 gap-2 lg:grid-cols-4">
        <div @class([$tile, 'border-red-200 bg-bad-bg' => $position['overdue_amount'] > 0, 'border-line' => $position['overdue_amount'] <= 0])>
            <span class="text-[12px] text-ink-soft">{{ __('credit.strip.owed') }}</span>
            <span class="font-bold tabular-nums">{{ $money::money($position['owed']) }}</span>
            @if ($position['overdue_amount'] > 0)<span class="text-[12px] text-bad-fg">{{ __('credit.strip.of_which_overdue', ['amount' => $money::money($position['overdue_amount'])]) }}</span>@endif
        </div>
        <div class="{{ $tile }} border-line">
            <span class="text-[12px] text-ink-soft">{{ __('credit.strip.unbilled') }}</span>
            <span class="font-bold tabular-nums">{{ $money::money($position['unbilled']) }}</span>
        </div>
        <div @class([$tile, 'border-red-200 bg-bad-bg' => $position['credit'] < 0, 'border-line' => $position['credit'] >= 0])>
            <span class="text-[12px] text-ink-soft">{{ __('credit.strip.credit') }}</span>
            <span @class(['font-bold tabular-nums', 'text-bad-fg' => $position['credit'] < 0])>@if ($position['credit'] < 0)<span class="sr-only">{{ __('payments.negative') }}</span>−@endif{{ $money::money(abs($position['credit'])) }}</span>
        </div>
        <div @class([$tile, 'border-red-200 bg-bad-bg' => $overLimit, 'border-line' => ! $overLimit])>
            <span class="text-[12px] text-ink-soft">{{ __('credit.strip.exposure') }}</span>
            <span class="font-bold tabular-nums">@if ($position['exposure'] < 0)−@endif{{ $money::money(abs($position['exposure'])) }}</span>
            <span class="text-[12px] text-ink-soft">{{ $position['limit'] === null ? __('companies.terms.no_limit') : __('credit.strip.limit_line', ['limit' => $money::money($position['limit']), 'state' => $overLimit ? __('credit.strip.over', ['amount' => $money::money(max(0, $position['exposure'] - $position['limit']))]) : __('credit.strip.free', ['amount' => $money::money($position['limit'] - $position['exposure'])])]) }}</span>
            @if ($pct !== null)
                <span class="mt-1 h-1.5 overflow-hidden rounded-full bg-muted-bg" aria-hidden="true"><span @class(['block h-full', 'bg-primary' => $pct < 80, 'bg-amber-400' => $pct >= 80 && ! $overLimit, 'bg-red-500' => $overLimit]) style="width: {{ $pct }}%"></span></span>
            @endif
        </div>
    </div>
</section>
