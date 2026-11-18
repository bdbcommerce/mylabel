{{-- A settlement (S12b spec §3.3): numbered cards read top-down; commands in the panel and in the sticky bar. --}}
@php($st = \App\Enums\InvestmentSettlementStatus::class)
@php($user = auth()->user())
@php($busy = __('crm.confirm.working'))
@php($card = 'overflow-hidden rounded-[14px] border border-line bg-white')
@php($head = 'border-b border-line px-4 py-3.5 sm:px-4.5')
@php($row = 'flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 border-b border-line px-4 py-2.5 text-sm last:border-b-0 sm:px-4.5')
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base font-normal outline-none focus:border-primary sm:min-h-9 sm:text-[13px]')
@php($text = fn ($amount) => ((float) $amount < 0 ? '−' : '').\App\Services\Documents\OfferDocument::money(abs((float) $amount)))
@php($title = $settlement->kind === \App\Enums\InvestmentSettlementKind::RunOff ? ($settlement->is_final ? __('investments_ui.settlement.final') : __('investments_ui.settlement.run_off')) : __('investments_ui.settlement.period'))
@php($canEdit = $user->can('update', $settlement))
@php($canDecide = $user->can('decide', $settlement))
@php($pendingRows = collect($snapshot['pending'] ?? []))
@php($confirmSummary = [
    [__('investments_ui.settlement.base'), $settlement->investor_base === null ? '—' : $text($settlement->investor_base)],
    [__('investments_ui.settlement.ledger.used'), $text($settlement->loss_used)],
    [__('investments_ui.settlement.ledger.carried'), $text($settlement->loss_carried_forward)],
    [__('investments_ui.settlement.share'), $text($settlement->investor_share)],
    [__('investments_ui.settlement.released'), $text($settlement->principal_released)],
    [__('investments_ui.principal.tied'), $text($settlement->principal_tied)],
    [__('investments_ui.settlement.pending'), (string) $pendingRows->count()],
    [__('investments_ui.settlement.pending_credit'), (string) $pendingRows->where('client_credit', '>', 0)->count()],
])
@php($buttonPrimary = 'inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto sm:text-[13px]')
@php($buttonSecondary = 'inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:w-auto sm:text-[13px]')
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.investments') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.investments') }}</a>
        <span aria-hidden="true">/</span>
        <a href="{{ route('crm.investments.show', $agreement) }}" class="font-mono hover:underline">{{ $agreement->number }}</a>
        <span aria-hidden="true">/</span>
        <span>{{ $title }}</span>
    </nav>

    @include('livewire.crm.investments.partials.alerts')

    <x-crm.document-page storage-key="crm-settlement-panel-open">
        <x-slot:title><span class="font-mono">{{ $agreement->number }}</span> · {{ $title }}</x-slot:title>
        <x-slot:badges>
            <x-crm.badge :tone="$settlement->status->tone()" data-settlement-status="{{ $settlement->status->value }}">{{ $settlement->status->label() }}</x-crm.badge>
            @if ($settlement->reopened_at && $draft)<x-crm.badge tone="warn">{{ __('investments_ui.settlement.reopened') }}</x-crm.badge>@endif
            @if ($settlement->self_approved)<x-crm.badge tone="warn">{{ __('investments_ui.settlement.self_approved') }}</x-crm.badge>@endif
        </x-slot:badges>
        <x-slot:total>
            @if ((float) $settlement->adjusted_base < 0 && ! $draft)<span class="text-bad-fg">{{ __('investments_ui.settlement.loss') }} <x-crm.money :amount="$settlement->investor_base" signed /></span>@else<x-crm.money :amount="$settlement->investor_share" />@endif
        </x-slot:total>

        <x-slot:actions>
            @if ($canEdit)
                <x-crm.panel-action icon="restore" :label="__('investments_ui.settlement.recompute')" wire:click="recompute" data-action="recompute" />
                <x-crm.panel-action icon="save" :label="__('investments_ui.form.save')" wire:click="saveInputs" data-action="save-inputs" />
                @if ($earlierOpen)
                    <x-crm.panel-action variant="primary" icon="check" :label="__('investments_ui.settlement.confirm')" disabled data-action="confirm" :hint="__('investments.settlements.errors.earlier_open', ['number' => $earlierOpen])" />
                @else
                    <x-crm.panel-action variant="primary" icon="check" :label="__('investments_ui.settlement.confirm')" data-action="confirm" wire-action="confirm"
                                        :confirm-title="__('investments_ui.settlement.confirm')" :confirm-body="__('investments_ui.settlement.confirm_body')" :confirm-summary="$confirmSummary" :confirm-busy="$busy" />
                @endif
            @endif
            @if ($canDecide)
                <p class="rounded-[9px] bg-warn-bg px-3 py-2 text-[13px] text-warn-fg">{{ __('investments_ui.settlement.confirmed_by', ['name' => \App\Models\User::find($settlement->confirmed_by)?->name, 'date' => $settlement->confirmed_at?->translatedFormat('j M')]) }}</p>
                @if ($user->can('approve', $settlement))
                    <x-crm.panel-action variant="primary" icon="check" :label="__('investments_ui.settlement.approve')" data-action="approve" wire-action="approve"
                                        :confirm-title="__('investments_ui.settlement.approve')" :confirm-body="__('investments_ui.settlement.approve_body')" :confirm-summary="$confirmSummary"
                                        :confirm-note="(int) $settlement->confirmed_by === $user->id ? __('investments_ui.settlement.self_note') : null" :confirm-busy="$busy" />
                @else
                    <x-crm.panel-action variant="primary" icon="check" :label="__('investments_ui.settlement.approve')" disabled data-action="approve" :hint="__('investments_ui.settlement.own_hint')" />
                @endif
                <x-crm.panel-action icon="undo" :label="__('investments_ui.settlement.send_back')" data-action="send-back" wire-action="sendBack"
                                    :confirm-title="__('investments_ui.settlement.send_back')" :confirm-body="__('investments_ui.settlement.send_back_body')" confirm-reason="required" :confirm-reason-label="__('investments_ui.actions.comment')" :confirm-busy="$busy" />
            @endif
            @can('reopen', $settlement)
                @if ($reopenRefusal === null)
                    <x-crm.panel-action icon="edit" :label="__('investments_ui.settlement.reopen')" data-action="reopen" wire-action="reopen"
                                        :confirm-title="__('investments_ui.settlement.reopen')" :confirm-body="__('investments_ui.settlement.reopen_body')" confirm-reason="required" :confirm-reason-label="__('crm.confirm.reason')" :confirm-busy="$busy" />
                @else
                    <x-crm.panel-action icon="edit" :label="__('investments_ui.settlement.reopen')" disabled data-action="reopen" :hint="$reopenRefusal" />
                @endif
            @endcan
            @if ($settlement->status === $st::Approved && $user->can('requestPayout', $agreement))
                <x-crm.panel-action icon="payments" :label="__('investments_ui.payout.request')" :href="route('crm.investments.show', $agreement).'#payout'" />
            @endif
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="settlement-file" :title="__('investments_ui.settlement.file')">
                <div class="px-4 pb-4 text-sm sm:px-4.5">
                    @if ($savedSourceFile)<a href="{{ route('crm.investments.files.show', $savedSourceFile->id) }}" class="text-primary hover:underline" data-source-file>{{ $savedSourceFile->original_name }}</a>@else<p class="text-ink-soft">{{ __('investments_ui.settlement.no_file') }}</p>@endif
                    @if ($canEdit)
                        <form wire:submit="saveSourceFile" class="mt-2">
                            <input type="file" wire:model="sourceFile" accept="application/pdf,image/jpeg,image/png" class="block w-full text-[13px]" aria-label="{{ __('investments_ui.settlement.file') }}">
                            @error('sourceFile')<p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                            @error('file')<p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                            <div class="mt-2 flex gap-2">
                                <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" data-action="save-source">{{ __('investments_ui.actions.upload') }}</button>
                                @if ($savedSourceFile)
                                    <button type="button" data-action="remove-source" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] px-3 text-sm font-semibold text-red-600 hover:bg-bad-bg sm:min-h-9 sm:text-[13px]"
                                            x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.actions.remove_file')) }}, body: {{ $js($savedSourceFile->original_name) }}, tone: 'danger', confirm: {{ $js(__('investments_ui.actions.remove_file')) }}, action: () => $wire.removeSourceFile() })">{{ __('investments_ui.actions.remove_file') }}</button>
                                @endif
                            </div>
                        </form>
                    @endif
                </div>
            </x-crm.panel-section>
            <x-crm.panel-section name="settlement-history" :title="__('crm.documents.history')">
                <x-crm.status-timeline :history="$settlement->statusHistory" :statuses="$st" />
            </x-crm.panel-section>
        </x-slot:sections>

        @if ($settlement->computed_at)
            <p class="text-[12.5px] text-ink-soft" data-computed-at>{{ __('investments_ui.settlement.computed_at', ['time' => $settlement->computed_at->translatedFormat('j M H:i')]) }}</p>
        @endif

        <section class="{{ $card }}" data-estimate>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">1 · {{ __('investments_ui.settlement.estimate') }}</h2></div>
            @foreach ([['revenue', $settlement->revenue_net], ['recovery', $settlement->recovery_revenue], ['cost', -$settlement->cost_of_sales], ['writeoff', -$settlement->writeoff_cost], ['margin', $settlement->gross_margin]] as [$key, $amount])
                <div @class([$row, 'font-semibold' => $key === 'margin'])><span>{{ __("investments_ui.settlement.rows.{$key}") }}</span><x-crm.money :amount="$amount" signed /></div>
            @endforeach
            <div class="{{ $row }} text-[12.5px] text-ink-soft"><span>{{ __('investments_ui.columns.pool') }} · {{ __('investments_ui.columns.contributed') }}</span><span><x-crm.money :amount="$settlement->pool_landed_cost" /> · <x-crm.money :amount="$settlement->contributions_total" /></span></div>
        </section>

        <section class="{{ $card }}" data-finance-inputs>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">2 · {{ __('investments_ui.settlement.finance') }}</h2></div>
            @if ($draft && $canEdit)
                @if ($errors->any())
                    <div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2.5 text-[13px] text-bad-fg sm:mx-4.5" role="alert" tabindex="-1" x-init="$el.focus()" data-error-summary>
                        <b>{{ __('investments_ui.form.fix') }}</b>
                        <ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                    </div>
                @endif
                <form wire:submit="saveInputs" class="grid gap-3 px-4 py-4 sm:grid-cols-3 sm:px-4.5" data-guard-scope novalidate
                      x-on:keydown.ctrl.s.prevent="$wire.saveInputs()" x-on:keydown.meta.s.prevent="$wire.saveInputs()">
                    <x-crm.unsaved-guard track-input :title="__('investments_ui.form.discard_title')" :body="__('investments_ui.form.discard_body')"
                                         :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
                    <label class="text-[13px] font-semibold">{{ __('investments_ui.settlement.other_costs') }}
                        <input type="text" inputmode="numeric" wire:model.live.blur="otherCosts" class="{{ $input }}" @error('other_costs') aria-invalid="true" @enderror>
                        @error('other_costs')<span class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
                    </label>
                    <label class="text-[13px] font-semibold">{{ __('investments_ui.settlement.profit_tax') }}
                        <input type="text" inputmode="numeric" wire:model.live.blur="profitTax" class="{{ $input }}" @error('profit_tax') aria-invalid="true" @enderror>
                        @error('profit_tax')<span class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
                    </label>
                    <label class="text-[13px] font-semibold">{{ __('investments_ui.settlement.final_profit') }} <span class="sr-only">{{ __('investments_ui.settlement.may_be_negative') }}</span>
                        <input type="text" inputmode="numeric" wire:model.live.blur="finalProfit" class="{{ $input }}" @error('final_profit') aria-invalid="true" aria-describedby="final-error" @enderror data-final-profit>
                        @error('final_profit')<span id="final-error" class="mt-1 block text-[12.5px] text-bad-fg">{{ $message }}</span>@enderror
                        <span class="mt-1 block text-[12px] font-normal text-ink-soft">{{ __('investments_ui.settlement.computed', ['amount' => $text($computed)]) }}
                            <button type="button" wire:click="useComputed" class="ml-1 cursor-pointer font-semibold text-primary underline" data-action="use-computed">{{ __('investments_ui.settlement.use') }}</button></span>
                        @php($typed = \App\Services\Investments\InvestmentAccounts::parseSum($finalProfit, true))
                        @if (is_int($typed) && (float) $typed !== (float) round($computed))
                            <span class="mt-0.5 block text-[12px] font-normal text-ink-soft" data-difference>{{ __('investments_ui.settlement.difference', ['amount' => $text($typed - round($computed))]) }}</span>
                        @endif
                    </label>
                    <label class="text-[13px] font-semibold sm:col-span-3">{{ __('investments_ui.settlement.note') }}
                        <textarea wire:model="financeNote" rows="2" class="{{ $input }} py-2"></textarea>
                    </label>
                </form>
            @else
                @foreach ([['other_costs', $settlement->other_costs], ['profit_tax', $settlement->profit_tax], ['final_profit', $settlement->final_profit]] as [$key, $amount])
                    <div class="{{ $row }}"><span>{{ __("investments_ui.settlement.{$key}") }}</span>@if ($amount === null)<span>—</span>@else<x-crm.money :amount="$amount" signed />@endif</div>
                @endforeach
                @if ($settlement->finance_note)<p class="px-4 py-2.5 text-[13px] whitespace-pre-line text-ink-soft sm:px-4.5">{{ $settlement->finance_note }}</p>@endif
            @endif
        </section>

        <section class="{{ $card }}" data-ledger>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">3 · {{ __('investments_ui.settlement.share_title') }}</h2></div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.columns.fraction') }}</span><span>{{ number_format((float) $settlement->funded_fraction * 100, 1, ',', '') }}%</span></div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.settlement.base') }}</span>@if ($settlement->investor_base === null)<span>—</span>@else<x-crm.money :amount="$settlement->investor_base" signed />@endif</div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.settlement.ledger.brought') }}</span><x-crm.money :amount="$settlement->loss_brought_forward" /></div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.settlement.ledger.used') }}</span><x-crm.money :amount="$settlement->loss_used" /></div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.settlement.ledger.carried') }}</span><x-crm.money :amount="$settlement->loss_carried_forward" /></div>
            @if ((float) $settlement->loss_lapsed > 0)
                <div class="{{ $row }}"><span>{{ __('investments_ui.settlement.ledger.lapsed') }} · {{ __('investments_ui.settlement.ledger.not_principal') }}</span><span class="line-through"><x-crm.money :amount="$settlement->loss_lapsed" /><span class="sr-only"> {{ __('investments_ui.settlement.ledger.not_charged') }}</span></span></div>
            @endif
            <div class="{{ $row }} font-semibold"><span>{{ __('investments_ui.settlement.share') }} ({{ rtrim(rtrim(number_format((float) $settlement->profit_share_pct, 2, ',', ''), '0'), ',') }}%)</span>
                <span>@if ((float) $settlement->adjusted_base < 0){{ __('investments_ui.settlement.no_share') }}@else<x-crm.money :amount="$settlement->investor_share" />@endif</span></div>
        </section>

        <section class="{{ $card }}" data-settlement-principal>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">4 · {{ __('investments_ui.show.principal') }}</h2></div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.settlement.released') }}</span><x-crm.money :amount="$settlement->principal_released" /></div>
            <div class="{{ $row }}"><span>{{ __('investments_ui.principal.tied') }}</span><x-crm.money :amount="$settlement->principal_tied" /></div>
            <p class="px-4 py-2.5 text-[12.5px] text-ink-soft sm:px-4.5">{{ $agreement->principal_terms->label() }} · {{ __('investments_ui.principal.hint') }}</p>
        </section>

        <section class="{{ $card }}" data-pending-sales>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">{{ __('investments_ui.settlement.pending') }}</h2></div>
            @forelse ($pendingRows as $sale)
                @php($invoice = $invoices->get($sale['client_invoice_id'] ?? ''))
                @php($client = $clients->get($sale['company_id'] ?? 0))
                <div class="{{ $row }}" data-pending-sale>
                    <span class="min-w-0 break-words">{{ $products[$sale['product_id']] ?? '—' }} · {{ rtrim(rtrim(number_format((float) $sale['qty'], 3, ',', ' '), '0'), ',') }}
                        <span class="block text-[12.5px] text-ink-soft">
                            @if ($client)@if ($user->can('view', $client))<a href="{{ route('crm.clients.show', $client) }}" class="text-primary hover:underline">{{ $client->displayName() }}</a>@else{{ $client->displayName() }}@endif · @endif
                            @if ($invoice)@if ($invoice->isVisibleTo($user))<a href="{{ route('crm.invoices.show', $invoice) }}" class="font-mono text-primary hover:underline">{{ $invoice->displayNumber() }}</a>@else<span class="font-mono">{{ $invoice->displayNumber() }}</span>@endif · @endif
                            {{ __('investments_ui.settlement.why.'.($sale['reason'] ?? 'unpaid')) }}@if (($sale['reason'] ?? null) === 'partly_paid' && $invoice) {{ \App\Services\Documents\OfferDocument::money($invoice->paid_total) }} / {{ \App\Services\Documents\OfferDocument::money($invoice->total) }}@endif
                        </span>
                        @if (($sale['client_credit'] ?? 0) > 0)
                            <a href="{{ route('crm.payments', ['company' => $sale['company_id']]) }}" class="mt-0.5 inline-block rounded bg-warn-bg px-1.5 text-[12px] font-semibold text-warn-fg hover:underline" data-client-credit>{{ __('investments_ui.settlement.client_credit', ['amount' => $text($sale['client_credit'])]) }}</a>
                        @endif</span>
                    <span class="text-right"><x-crm.money :amount="$sale['revenue_net']" /><span class="block text-[12px] text-ink-soft">{{ __('investments_ui.settlement.rows.cost') }} <x-crm.money :amount="$sale['cost_total']" /></span></span>
                </div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.settlement.none') }}</p>
            @endforelse
        </section>

        <section class="{{ $card }}" data-recognised>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">{{ __('investments_ui.settlement.recognised') }}</h2></div>
            @forelse ($settlement->lines->groupBy('product_id') as $lines)
                <details class="border-b border-line last:border-b-0">
                    <summary class="{{ $row }} cursor-pointer list-none border-b-0"><span>{{ $lines->first()->product?->name ?? '—' }} · {{ rtrim(rtrim(number_format((float) $lines->sum('qty'), 3, ',', ' '), '0'), ',') }}</span><x-crm.money :amount="$lines->sum('revenue_net')" /></summary>
                    @foreach ($lines as $line)
                        <div class="flex justify-between px-6 py-1.5 text-[12.5px] text-ink-soft"><span>{{ $line->kind->label() }} · {{ $line->paid_on?->translatedFormat('j M Y') }}</span><span><x-crm.money :amount="$line->revenue_net" /> / <x-crm.money :amount="$line->cost_total" /></span></div>
                    @endforeach
                </details>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.settlement.none') }}</p>
            @endforelse
        </section>

        <section class="{{ $card }}" data-carry-out>
            <div class="{{ $head }}"><h2 class="text-[15px] font-bold">{{ __('investments_ui.show.carry_out') }}</h2></div>
            @forelse ($snapshot['unsold'] ?? [] as $unsold)
                <div class="{{ $row }}"><span>{{ $products[$unsold['product_id']] ?? '—' }} · {{ rtrim(rtrim(number_format((float) $unsold['qty'], 3, ',', ' '), '0'), ',') }}</span><x-crm.money :amount="$unsold['cost_total']" /></div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.settlement.none') }}</p>
            @endforelse
        </section>

        {{-- Sticky command bar (Q2 A, design review Major 2): the same commands as the panel, reachable while finance types. --}}
        @if ($canEdit || $canDecide)
            <div class="sticky bottom-0 z-20 -mx-4 mt-2 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-sticky-bar>
                @if ($canEdit)
                    <button type="button" wire:click="recompute" class="{{ $buttonSecondary }}" data-bar-action="recompute"><x-crm.icon name="restore" :size="15" /> {{ __('investments_ui.settlement.recompute') }}</button>
                    <button type="button" wire:click="saveInputs" class="{{ $buttonSecondary }}" data-bar-action="save"><x-crm.icon name="save" :size="15" /> {{ __('investments_ui.form.save') }}</button>
                    <button type="button" class="{{ $buttonPrimary }}" data-bar-action="confirm" @disabled($earlierOpen) @if ($earlierOpen) title="{{ __('investments.settlements.errors.earlier_open', ['number' => $earlierOpen]) }}" @endif
                            x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.settlement.confirm')) }}, body: {{ $js(__('investments_ui.settlement.confirm_body')) }}, confirm: {{ $js(__('investments_ui.settlement.confirm')) }}, busy: {{ $js($busy) }}, summary: {{ $js($confirmSummary) }}, action: () => $wire.confirm() })">{{ __('investments_ui.settlement.confirm') }}…</button>
                @endif
                @if ($canDecide)
                    <button type="button" class="{{ $buttonSecondary }}" data-bar-action="send-back"
                            x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.settlement.send_back')) }}, body: {{ $js(__('investments_ui.settlement.send_back_body')) }}, confirm: {{ $js(__('investments_ui.settlement.send_back')) }}, reason: 'required', reasonLabel: {{ $js(__('investments_ui.actions.comment')) }}, busy: {{ $js($busy) }}, action: (input) => $wire.sendBack(input.reason) })">{{ __('investments_ui.settlement.send_back') }}…</button>
                    @if ($user->can('approve', $settlement))
                        <button type="button" class="{{ $buttonPrimary }}" data-bar-action="approve"
                                x-on:click="$store.confirm.ask({ title: {{ $js(__('investments_ui.settlement.approve')) }}, body: {{ $js(__('investments_ui.settlement.approve_body')) }}, confirm: {{ $js(__('investments_ui.settlement.approve')) }}, busy: {{ $js($busy) }}, summary: {{ $js($confirmSummary) }}, action: () => $wire.approve() })">{{ __('investments_ui.settlement.approve') }}…</button>
                    @else
                        <button type="button" class="{{ $buttonPrimary }}" disabled data-bar-action="approve" title="{{ __('investments_ui.settlement.own_hint') }}">{{ __('investments_ui.settlement.approve') }}…</button>
                        <span class="w-full text-[12.5px] text-ink-soft sm:w-auto">{{ __('investments_ui.settlement.own_hint') }}</span>
                    @endif
                @endif
            </div>
        @endif
    </x-crm.document-page>
</div>
