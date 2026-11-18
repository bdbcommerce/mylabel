{{--
    Moliya tab (S11 spec §3.7, review §4.1 without C; display only until the credit block in Part C). Left: exposure
    (owed A, not yet invoiced B, unallocated credit D, exposure A + B − D against the limit), overdue and open invoices.
    Right: not-yet-invoiced orders, unallocated payments + "Refund money…" and refunds (admin / finance only, Q8).
    Amounts for every viewer with client-invoices.view; invoice numbers as links only when the viewer may open them.
--}}
@php($position = $this->creditPosition)
@php($lists = $this->finance)
@php($user = auth()->user())
@php($card = 'overflow-hidden rounded-[14px] border border-line bg-white')
@php($head = 'border-b border-line px-4 py-3.5 sm:px-4.5')
@php($invoiceRef = fn ($invoice) => $invoice->isVisibleTo($user)
    ? '<a href="'.e(route('crm.invoices.show', $invoice)).'" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">'.e($invoice->number).'</a>'
    : '<span class="font-mono font-semibold whitespace-nowrap">'.e($invoice->number).'</span>')
@php($signed = fn (float $amount) => ($amount < 0 ? '<span class="sr-only">'.e(__('payments.negative')).'</span>−' : '').e(\App\Services\Documents\OfferDocument::money(abs($amount))))
<div class="grid gap-4 min-[1100px]:grid-cols-2" data-finance-tab>
    <div class="flex min-w-0 flex-col gap-4">
        <section class="{{ $card }}" aria-labelledby="fin-exposure" data-exposure>
            <div class="{{ $head }}"><h2 id="fin-exposure" class="text-[15px] font-bold">{{ __('finance.exposure.title') }}</h2></div>
            <div class="px-4 py-3 sm:px-4.5">
                <x-crm.credit-summary :check="$position" />
                @if ($company->is_investor && $user->can('investments.view'))<p class="mt-1 text-[12px] text-ink-soft" data-investment-credit-note>{{ __('investments_ui.company.credit_note') }}</p>@endif
                @if ($position['overdue_amount'] > 0)<p class="mt-1 text-[12px] text-bad-fg">{{ __('finance.exposure.of_which_overdue', ['amount' => \App\Services\Documents\OfferDocument::money($position['overdue_amount'])]) }}</p>@endif
                <p class="mt-2 flex justify-between gap-3 text-sm text-ink-soft sm:text-[13px]"><span>{{ __('finance.exposure.terms') }}</span><span>{{ $company->payment_terms_days ? trans_choice('companies.terms.days', $company->payment_terms_days, ['count' => $company->payment_terms_days]) : __('invoices.due.on_invoice_date') }}</span></p>
            </div>
            @if ($position['limit'] === null)
                <p class="border-t border-line px-4 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5" data-d2-note>{{ __('finance.exposure.no_limit_note') }}</p>
            @endif
            @if ($user->can('setCreditTerms', $company))
                <a href="{{ route('crm.clients.show', ['company' => $company, 'tab' => 'overview']) }}" class="block border-t border-line px-4 py-2.5 text-[13px] font-semibold text-primary hover:underline sm:px-4.5">{{ __('finance.exposure.edit_terms') }}</a>
            @endif
        </section>

        <section class="{{ $card }}" aria-labelledby="fin-overdue" data-overdue-card>
            <div class="{{ $head }}"><h2 id="fin-overdue" class="text-[15px] font-bold">{{ __('finance.overdue.title') }}</h2></div>
            @forelse ($position['overdue'] as $invoice)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5" wire:key="fin-overdue-{{ $invoice->id }}">
                    <span>{!! $invoiceRef($invoice) !!} <span class="text-[12.5px] font-semibold text-bad-fg">{{ trans_choice('invoices.due.overdue_days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()]) }}</span></span>
                    <x-crm.money :amount="$invoice->remaining()" />
                </div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('finance.overdue.none') }}</p>
            @endforelse
        </section>

        <section class="{{ $card }}" aria-labelledby="fin-open" data-open-invoices>
            <div class="{{ $head }} flex flex-wrap items-center gap-2">
                <h2 id="fin-open" class="text-[15px] font-bold">{{ __('finance.open.title') }}</h2>
                <a href="{{ route('crm.invoices', ['company' => $company->id]) }}" class="ml-auto inline-flex min-h-11 items-center text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('finance.open.all') }}</a>
            </div>
            @forelse ($lists['invoices'] as $invoice)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5" wire:key="fin-open-{{ $invoice->id }}">
                    <span>{!! $invoiceRef($invoice) !!} <span class="text-[12.5px] text-ink-soft">{{ __('payments.allocate.due', ['date' => $invoice->due_date?->translatedFormat('j M Y')]) }}</span></span>
                    <span class="text-right"><x-crm.money :amount="$invoice->remaining()" /><span class="block text-[12px] text-ink-soft">{{ __('finance.open.of', ['total' => \App\Services\Documents\OfferDocument::money($invoice->total)]) }}</span></span>
                </div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('finance.open.none') }}</p>
            @endforelse
        </section>
    </div>

    <div class="flex min-w-0 flex-col gap-4">
        <section class="{{ $card }}" aria-labelledby="fin-unbilled" data-unbilled-orders>
            <div class="{{ $head }}"><h2 id="fin-unbilled" class="text-[15px] font-bold">{{ __('finance.unbilled.title') }}</h2></div>
            @forelse ($position['unbilled_orders'] as $row)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5" wire:key="fin-unbilled-{{ $row['order']->id }}">
                    @if ($row['order']->isVisibleTo($user))
                        <a href="{{ route('crm.orders.show', $row['order']) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">{{ $row['order']->number }}</a>
                    @else
                        <span class="font-mono font-semibold whitespace-nowrap">{{ $row['order']->number }}</span>
                    @endif
                    <x-crm.money :amount="$row['amount']" />
                </div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('finance.unbilled.none') }}</p>
            @endforelse
        </section>

        @if ($user->can('payments.view'))
            <section class="{{ $card }}" aria-labelledby="fin-payments" data-unallocated-payments>
                <div class="{{ $head }} flex flex-wrap items-center gap-2">
                    <h2 id="fin-payments" class="text-[15px] font-bold">{{ __('finance.payments.title') }}</h2>
                    @if ($position['credit'] > 0 && $user->can('create', [\App\Models\Refund::class, $company]))
                        <button type="button" wire:click="openRefund({{ $company->id }})" class="ml-auto inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9" data-action="refund">{{ __('refunds.create.action') }}</button>
                    @endif
                </div>
                @forelse ($lists['payments'] as $payment)
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5" wire:key="fin-payment-{{ $payment->id }}">
                        <span><a href="{{ route('crm.payments.show', $payment) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">{{ $payment->number }}</a> <span class="text-[12.5px] text-ink-soft">{{ $payment->paid_at?->translatedFormat('j M Y') }}</span></span>
                        <x-crm.money :amount="$payment->unallocated_amount" />
                    </div>
                @empty
                    <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('finance.payments.none') }}</p>
                @endforelse
            </section>
        @endif

        @if ($user->can('refunds.view'))
            <section class="{{ $card }}" aria-labelledby="fin-refunds" data-refunds-card>
                <div class="{{ $head }}"><h2 id="fin-refunds" class="text-[15px] font-bold">{{ __('crm.nav.refunds') }}</h2></div>
                @forelse ($lists['refunds'] as $refund)
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5" wire:key="fin-refund-{{ $refund->id }}">
                        <span><a href="{{ route('crm.refunds.show', $refund) }}" class="font-mono font-semibold whitespace-nowrap text-primary hover:underline">{{ $refund->number }}</a> <x-crm.badge :tone="$refund->status->tone()">{{ $refund->status->label() }}</x-crm.badge></span>
                        <x-crm.money :amount="$refund->amount" />
                    </div>
                @empty
                    <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('finance.refunds.none') }}</p>
                @endforelse
            </section>
        @endif
    </div>
</div>
