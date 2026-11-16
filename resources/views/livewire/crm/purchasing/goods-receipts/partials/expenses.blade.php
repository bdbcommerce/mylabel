{{--
    Additional costs and the landed-cost estimate (S12 spec §3.6 / §3.7), money roles only. An approver edits expenses
    while the receipt waits (dialog per expense); others and every other state see them read-only. Landed cost comes
    from GoodsReceiptView (stored allocations once posted, a preview before); nothing is computed in the browser.
--}}
@php($manage = $user->can('manageExpenses', $receipt))
@php($active = $expenses->whereNull('cancelled_at'))
@php($nothingAccepted = $receipt->items->every(fn ($item) => (float) $item->qty_received <= 0))
<section class="overflow-hidden rounded-[14px] border border-line bg-white" data-expenses>
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
        <h2 class="text-[15px] font-bold">{{ __('purchasing.gr.expenses') }}</h2>
        @if ($manage && ! $nothingAccepted)
            <button type="button" wire:click="newExpense" class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9 sm:w-auto" data-action="add-expense">
                <x-crm.icon name="plus" :size="15" /> {{ __('purchasing.gr.add_expense') }}
            </button>
        @endif
    </div>
    @if ($nothingAccepted && $receipt->isWaiting())
        <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5" data-nothing-accepted>{{ __('purchasing.gr.no_expenses_nothing_accepted') }}</p>
    @elseif ($expenses->isEmpty())
        <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5" data-no-expenses>{{ __('purchasing.gr.no_expenses') }}</p>
    @else
        <ul class="divide-y divide-line">
            @foreach ($expenses as $expense)
                <li wire:key="expense-{{ $expense->id }}" @class(['flex flex-wrap items-start justify-between gap-2 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]', 'line-through opacity-60' => $expense->cancelled_at !== null, 'shadow-[inset_3px_0_0_var(--color-red-500)]' => isset($landed['errors'][$expense->id])]) data-expense="{{ $expense->id }}">
                    <div class="min-w-0">
                        <b>{{ $expense->type->label() }}@if ($expense->type_text) · {{ $expense->type_text }}@endif</b>
                        <x-crm.badge tone="muted">{{ $expense->allocation_method->label() }}</x-crm.badge>
                        <span class="block break-words text-ink-soft">{{ $expense->providerLabel() }}@if ($expense->provider?->status === $blockedStatus) <span class="font-semibold text-bad-fg">· {{ __('purchasing.create.blocked') }}</span>@endif</span>
                        @if ($expense->document_number || $expense->document_date)<span class="block text-xs text-ink-soft">{{ collect([$expense->document_number, $expense->document_date?->translatedFormat('j M Y')])->filter()->implode(' · ') }}</span>@endif
                        @if (isset($landed['errors'][$expense->id]))<span class="mt-1 block text-[12.5px] font-semibold text-bad-fg" data-expense-error>{{ $landed['errors'][$expense->id] }}</span>@endif
                        @if ($expense->cancelled_at)<span class="block text-xs font-semibold">{{ __('purchasing.gr.expense_cancelled') }}</span>@endif
                    </div>
                    <div class="flex items-start gap-2 text-right">
                        <div>
                            <x-crm.money :amount="$expense->amount" class="font-semibold" />
                            <span class="block text-xs text-ink-soft">{{ __('purchasing.fields.vat') }} {{ (float) $expense->vat_rate }}% · {{ \App\Services\Documents\OfferDocument::money($expense->vat_amount) }}</span>
                            @if ($receipt->isPosted() && $expense->sync_state)
                                <x-crm.sync-badge :state="$expense->sync_state" :awaiting="$expense->awaitsReceiptInOneC() ? 'receipt' : ($expense->awaitsProviderInOneC() ? 'provider' : null)" class="mt-1" />
                            @endif
                        </div>
                        @if ($manage)
                            <x-crm.row-menu :label="__('purchasing.gr.expense_menu')">
                                <x-crm.row-menu-item wire:click="editExpense({{ $expense->id }})">{{ __('purchasing.actions.edit') }}</x-crm.row-menu-item>
                                @php($deleteAsk = ['title' => __('purchasing.gr.delete_expense_title'), 'body' => $expense->type->label().' · '.\App\Services\Documents\OfferDocument::money($expense->amount), 'confirm' => __('purchasing.actions.delete'), 'busy' => __('crm.confirm.working'), 'tone' => 'danger'])
                                <x-crm.row-menu-item danger x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from($deleteAsk) }}, { action: () => $wire.deleteExpense({{ $expense->id }}) }))">{{ __('purchasing.actions.delete') }}</x-crm.row-menu-item>
                            </x-crm.row-menu>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        <p class="border-t border-line px-4 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5" data-expenses-footer>
            {{ __('purchasing.gr.expenses_footer', ['count' => $active->count(), 'total' => \App\Services\Documents\OfferDocument::money($active->sum('amount')), 'vat' => \App\Services\Documents\OfferDocument::money($active->sum('vat_amount')), 'net' => \App\Services\Documents\OfferDocument::money($active->sum(fn ($expense) => $expense->netAmount()))]) }}
            @if ($receipt->isPosted()) · {{ __('purchasing.gr.stored_at_approval') }}@endif
        </p>
    @endif
</section>

@if ($landed && $landed['lines'] !== [])
    <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-landed-cost>
        <h2 class="border-b border-line px-4 py-3.5 text-[15px] font-bold sm:px-4.5">{{ __('purchasing.gr.landed_title') }}</h2>
        <ul class="divide-y divide-line sm:hidden">
            @foreach ($landed['lines'] as $row)
                <li class="px-4 py-3 text-sm" wire:key="landed-card-{{ $row['goods_receipt_item_id'] }}">
                    <b class="block">{{ $row['line_no'] }}. {{ $row['name'] }}</b>
                    <dl class="mt-1 grid grid-cols-2 gap-x-3 gap-y-0.5">
                        <dt class="text-ink-soft">{{ __('purchasing.gr.landed_columns.qty') }}</dt><dd class="text-right tabular-nums">{{ $qty($row['qty']) }}</dd>
                        <dt class="text-ink-soft">{{ __('purchasing.gr.unit_net') }}</dt><dd class="text-right"><x-crm.money :amount="$row['unit_net']" :currency="false" /></dd>
                        <dt class="text-ink-soft">{{ __('purchasing.gr.landed_columns.line_expenses') }}</dt><dd class="text-right"><x-crm.money :amount="$row['expenses']" :currency="false" /></dd>
                        <dt class="text-ink-soft">{{ __('purchasing.gr.expense_per_unit') }}</dt><dd class="text-right"><x-crm.money :amount="$row['expense_per_unit']" :currency="false" /></dd>
                        <dt class="font-semibold">{{ __('purchasing.gr.landed_unit') }}</dt><dd class="text-right font-semibold"><x-crm.money :amount="$row['landed_unit']" :currency="false" /></dd>
                        <dt class="text-ink-soft">{{ __('purchasing.gr.landed_total') }}</dt><dd class="text-right"><x-crm.money :amount="$row['landed_total']" :currency="false" /></dd>
                    </dl>
                </li>
            @endforeach
        </ul>
        <div class="hidden overflow-x-auto sm:block">
            <table class="w-full border-collapse text-[13px]">
                <thead>
                    <tr>
                        @foreach (['product', 'qty', 'unit_net', 'line_expenses', 'expense_per_unit', 'landed_unit', 'landed_total'] as $column)
                            <th @class(['border-b border-line px-3 py-2.5 text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-left' => $column === 'product', 'text-right' => $column !== 'product'])>{{ __("purchasing.gr.landed_columns.{$column}") }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($landed['lines'] as $row)
                        <tr class="border-b border-line last:border-b-0" wire:key="landed-{{ $row['goods_receipt_item_id'] }}" data-landed-line="{{ $row['line_no'] }}">
                            <td class="px-3 py-2.5">{{ $row['line_no'] }}. {{ $row['name'] }}</td>
                            <td class="px-3 py-2.5 text-right tabular-nums">{{ $qty($row['qty']) }}</td>
                            <td class="px-3 py-2.5 text-right"><x-crm.money :amount="$row['unit_net']" :currency="false" /></td>
                            <td class="px-3 py-2.5 text-right"><x-crm.money :amount="$row['expenses']" :currency="false" /></td>
                            <td class="px-3 py-2.5 text-right"><x-crm.money :amount="$row['expense_per_unit']" :currency="false" /></td>
                            <td class="px-3 py-2.5 text-right font-semibold"><x-crm.money :amount="$row['landed_unit']" :currency="false" /></td>
                            <td class="px-3 py-2.5 text-right"><x-crm.money :amount="$row['landed_total']" :currency="false" /></td>
                        </tr>
                    @endforeach
                    <tr class="border-t border-line font-semibold">
                        <td class="px-3 py-2.5" colspan="3">{{ __('purchasing.gr.landed_total_row') }}</td>
                        <td class="px-3 py-2.5 text-right"><x-crm.money :amount="$landed['total']['expenses']" :currency="false" /></td>
                        <td colspan="2"></td>
                        <td class="px-3 py-2.5 text-right" data-landed-total><x-crm.money :amount="$landed['total']['landed_total']" :currency="false" /></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="border-t border-line px-4 py-2.5 text-[12px] text-ink-soft sm:px-4.5">{{ __('purchasing.gr.estimate_note') }}</p>
    </section>
@endif
