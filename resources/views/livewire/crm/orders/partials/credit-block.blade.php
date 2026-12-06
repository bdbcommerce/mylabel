{{--
    The credit block on a new order (S11 Part C, spec §3.10): computed when the page renders, so the block shows before
    anyone clicks (and again in the accept dialog and under lock on confirm). Blocked: the red box with the reasons
    (over the limit by X; overdue invoices, linked only for viewers who may open them) and the exposure table, then
    the commands: "Accept anyway…" for admin / finance (not on their own / managed order, D4, except a sole admin) and
    "Ask finance to approve…" for whoever may accept (optional comment, once per 30 minutes). Finance sees the open
    request. $creditCheck is passed in (CreditPosition::check() for this order).
--}}
@php($quick = $quick ?? false)
@php($suffix = $quick ? 'q' : 'p')
@php($user = auth()->user())
@if ($creditCheck['blocked'])
    @php($request = $order->credit_approval_requested_at ? $order->statusHistory()->where('event', \App\Enums\DocumentHistoryEvent::CreditApprovalRequested)->with('user:id,name')->latest('id')->first() : null)
    @php($money = \App\Services\Documents\OfferDocument::class)
    <div class="rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg" role="note" id="credit-block-{{ $suffix }}" data-credit-block>
        <p class="flex items-center gap-1.5 font-bold"><x-crm.icon name="lock" :size="15" /> {{ __('credit.block.title') }}</p>
        <ul class="mt-1 list-disc pl-5">
            @if ($creditCheck['no_credit'])
                <li data-reason="no-credit">{{ __('credit.block.no_credit', ['amount' => $money::money($creditCheck['over_by'])]) }}</li>
            @elseif ($creditCheck['over_limit'])
                <li data-reason="limit">{{ __('credit.block.over_limit', ['amount' => $money::money($creditCheck['over_by']), 'exposure' => $money::money($creditCheck['exposure_with_order']), 'limit' => $money::money($creditCheck['limit'])]) }}</li>
            @endif
            @if ($creditCheck['overdue']->isNotEmpty())
                @if ($creditCheck['overdue']->every(fn ($invoice) => $invoice->isVisibleTo($user)))
                    @foreach ($creditCheck['overdue'] as $invoice)
                        <li data-reason="overdue">{!! __('credit.block.overdue', [
                            'invoice' => '<a href="'.e(route('crm.invoices.show', $invoice)).'" class="font-mono font-bold whitespace-nowrap underline">'.e($invoice->number).'</a>',
                            'days' => e(trans_choice('invoices.due.overdue_days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()])),
                            'amount' => e($money::money($invoice->remaining())),
                        ]) !!}</li>
                    @endforeach
                @else
                    <li data-reason="overdue">{{ trans_choice('credit.block.overdue_count', $creditCheck['overdue']->count(), ['count' => $creditCheck['overdue']->count()]) }} · {{ $money::money($creditCheck['overdue_amount']) }} {{ __('crm.documents.currency') }}</li>
                @endif
            @endif
        </ul>
        <details class="mt-1.5" @if ($user->hasRole('finance')) open @endif>
            <summary class="cursor-pointer font-semibold">{{ __('credit.block.breakdown') }}</summary>
            <x-crm.credit-summary :check="$creditCheck" with-order class="mt-1 text-ink" />
        </details>
    </div>

    @if ($request && $user->hasAnyRole(['admin', 'finance']))
        <div class="rounded-[11px] border border-line bg-info-bg px-3 py-2.5 text-[13px] text-info-fg" data-credit-request>
            {{ __('credit.ask.by', ['name' => $request->user?->name ?? '—', 'time' => $request->created_at?->copy()->setTimezone(config('app.timezone'))->format('H:i')]) }}@if ($request->comment): «{{ $request->comment }}»@endif
        </div>
    @endif

    @if ($user->hasAnyRole(['admin', 'finance']) && $order->isVisibleTo($user))
        @php($unpricedCount ??= \App\Services\Documents\UnpricedLines::count($order->items))
        @if ($unpricedCount > 0)
            {{-- User 2026-12-06: lines with no price block "Accept anyway" too (the server refuses it). --}}
            <x-crm.panel-action icon="check" :label="__('credit.override.action')" data-action="accept-anyway" disabled aria-describedby="credit-unpriced-{{ $suffix }}" />
            <p id="credit-unpriced-{{ $suffix }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft">{{ \App\Services\Documents\UnpricedLines::orderMessage($unpricedCount) }}</p>
        @elsecan('acceptOverCredit', $order)
            <x-crm.panel-action :variant="$user->can('accept', $order) ? 'secondary' : 'primary'" icon="check" :label="__('credit.override.action')" data-action="accept-anyway"
                                x-on:click="crmAcceptOverCredit($wire, $el)" :hint="__('credit.override.hint')" />
        @else
            <x-crm.panel-action icon="check" :label="__('credit.override.action')" data-action="accept-anyway" disabled aria-describedby="credit-d4-{{ $suffix }}" />
            <p id="credit-d4-{{ $suffix }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft" data-d4>{{ __('credit.override.d4') }}</p>
        @endcan
    @endif

    @can('accept', $order)
        @php($next = $order->credit_approval_requested_at?->copy()->addMinutes(\App\Services\Documents\OrderWorkflow::CREDIT_REQUEST_COOLDOWN))
        @php($recipients = \App\Jobs\NotifyFinanceOfCreditApproval::recipients()->count())
        @if ($next && $next->isFuture())
            <x-crm.panel-action icon="send" :label="__('credit.ask.action')" data-action="ask-finance" disabled aria-describedby="credit-asked-{{ $suffix }}" />
            <p id="credit-asked-{{ $suffix }}" class="-mt-1 px-1 text-[12.5px] text-ink-soft" role="status" data-asked>{{ __('credit.ask.asked', ['time' => $order->credit_approval_requested_at->copy()->setTimezone(config('app.timezone'))->format('H:i'), 'next' => $next->copy()->setTimezone(config('app.timezone'))->format('H:i')]) }}</p>
        @else
            <x-crm.panel-action icon="send" :label="__('credit.ask.action')" data-action="ask-finance"
                                wire-action="askFinance" :confirm-title="__('credit.ask.title')"
                                :confirm-body="trans_choice('credit.ask.body', $recipients, ['count' => $recipients])"
                                :confirm-note="__('credit.ask.cooldown')" :confirm-label="__('credit.ask.confirm')" :confirm-busy="__('crm.confirm.working')"
                                confirm-reason="optional" :confirm-reason-label="__('credit.ask.comment')"
                                :hint="$recipients === 0 ? __('credit.ask.nobody') : __('credit.ask.hint')" />
        @endif
    @endcan
@endif
