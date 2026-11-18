{{-- One investment agreement (S12b spec §3.2). --}}
@php($s = \App\Enums\InvestmentAgreementStatus::class)
@php($badge = $agreement->badge())
@php($user = auth()->user())
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
@php($card = 'overflow-hidden rounded-[14px] border border-line bg-white')
@php($cardHead = 'flex flex-wrap items-baseline justify-between gap-2 border-b border-line px-4 py-3.5 sm:px-4.5')
@php($pct = fn (float $value) => number_format($value * 100, 1, ',', '').'%')
@php($editing = $user->can('update', $agreement))
@php($contributed = \App\Services\Investments\InvestmentFigures::contributed($agreement))
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.investments') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.investments') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $agreement->number }}</span>
    </nav>

    @include('livewire.crm.investments.partials.alerts')

    <x-crm.document-page storage-key="crm-investment-panel-open">
        <x-slot:title><span class="font-mono">{{ $agreement->number }}</span></x-slot:title>
        <x-slot:badges>
            <x-crm.badge :tone="$badge['tone']" data-agreement-badge="{{ $badge['state'] }}">{{ $badge['label'] }}</x-crm.badge>
            @if ($chain->count() > 1)<x-crm.badge tone="muted">{{ __('investments_ui.show.period_n', ['n' => $chain->search(fn ($item) => $item->id === $agreement->id) + 1]) }}</x-crm.badge>@endif
            @if ($agreement->self_activated)<x-crm.badge tone="warn">{{ __('investments_ui.show.self_activated') }}</x-crm.badge>@endif
        </x-slot:badges>
        <x-slot:total><x-crm.money :amount="$contributed" /></x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.investments.partials.agreement-actions')
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="investment-details" :title="__('investments_ui.show.details')">
                <dl class="{{ $dl }}">
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.investor') }}</dt>
                    <dd class="break-words"><a href="{{ route('crm.clients.show', ['company' => $agreement->company, 'tab' => 'investor']) }}" class="text-primary hover:underline">{{ $agreement->company->displayName() }}</a></dd>
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.contact') }}</dt><dd>{{ $agreement->contact?->name ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.paper') }}</dt>
                    <dd class="break-words">{{ $agreement->paper_number ?? '—' }}@if ($agreement->signed_on) · {{ $agreement->signed_on->translatedFormat('j M Y') }}@endif
                        @if ($scanFile)<a href="{{ route('crm.investments.files.show', $scanFile->id) }}" class="block text-primary hover:underline" data-scan-link>{{ $scanFile->original_name }}</a>@endif</dd>
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.period') }}</dt>
                    <dd>{{ $agreement->starts_on?->translatedFormat('j M Y') ?? '—' }} – {{ $agreement->ends_on?->translatedFormat('j M Y') ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.share') }}</dt>
                    <dd>{{ __('investments_ui.show.share_text', ['pct' => rtrim(rtrim(number_format((float) $agreement->profit_share_pct, 2, ',', ''), '0'), ',')]) }}</dd>
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.committed') }}</dt><dd>@if ($agreement->committed_amount !== null)<x-crm.money :amount="$agreement->committed_amount" />@else — @endif</dd>
                    <dt class="text-ink-soft">{{ __('investments_ui.fields.principal_terms') }}</dt><dd>{{ $agreement->principal_terms->label() }}</dd>
                    <dt class="text-ink-soft">{{ __('crm.documents.created') }}</dt><dd>{{ $agreement->created_at?->translatedFormat('j M Y') }} · {{ $agreement->creator?->name }}</dd>
                    @if ($agreement->activated_at)<dt class="text-ink-soft">{{ __('investments_ui.fields.activated') }}</dt><dd>{{ $agreement->activated_at->translatedFormat('j M Y') }} · {{ $agreement->activator?->name }}</dd>@endif
                    @if ($agreement->cancel_reason)<dt class="text-ink-soft">{{ __('investments_ui.fields.cancel_reason') }}</dt><dd class="break-words text-bad-fg">{{ $agreement->cancel_reason }}</dd>@endif
                </dl>
            </x-crm.panel-section>

            <x-crm.panel-section name="investment-chain" :title="__('investments_ui.show.chain')">
                <ol class="space-y-1.5 px-4 pb-4 text-sm sm:px-4.5" data-chain>
                    @foreach ($chain as $link)
                        <li class="flex flex-wrap items-center justify-between gap-2">
                            @if ($link->id === $agreement->id)<b class="font-mono">{{ $link->number }}</b>@else<a href="{{ route('crm.investments.show', $link->id) }}" class="font-mono text-primary hover:underline">{{ $link->number }}</a>@endif
                            <x-crm.badge :tone="$link->badge()['tone']">{{ $link->badge()['label'] }}</x-crm.badge>
                        </li>
                    @endforeach
                    @if ($agreement->status === $s::RunOff && $agreement->renewal === null)<li class="text-[12.5px] text-ink-soft">{{ __('investments_ui.show.not_renewed') }}</li>@endif
                </ol>
            </x-crm.panel-section>

            <x-crm.panel-section name="investment-principal" :title="__('investments_ui.show.principal')">
                @include('livewire.crm.investments.partials.principal', ['principal' => $principal])
            </x-crm.panel-section>

            <x-crm.panel-section name="investment-loss" :title="__('investments_ui.show.loss_balance')">
                <p class="px-4 pb-4 text-sm sm:px-4.5" data-loss-balance><x-crm.money :amount="$lossBalance" /><span class="block text-[12.5px] text-ink-soft">{{ __('investments_ui.show.loss_hint') }}</span></p>
            </x-crm.panel-section>

            <x-crm.panel-section name="investment-settlements" :title="__('investments_ui.show.settlements')">
                <ul class="divide-y divide-line px-4 pb-3 text-sm sm:px-4.5" data-settlements>
                    @forelse ($agreement->settlements->sortBy('id') as $settlement)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <a href="{{ route('crm.investments.settlements.show', ['agreement' => $agreement->id, 'settlement' => $settlement->id]) }}" class="text-primary hover:underline">{{ $settlement->kind->label() }} · {{ $settlement->cut_off_on->translatedFormat('j M Y') }}</a>
                            <x-crm.badge :tone="$settlement->status->tone()">{{ $settlement->status->label() }}</x-crm.badge>
                        </li>
                    @empty
                        <li class="py-2 text-ink-soft">{{ __('investments_ui.show.no_settlements') }}</li>
                    @endforelse
                </ul>
            </x-crm.panel-section>

            <x-crm.panel-section name="investment-payouts" :title="__('investments_ui.show.payouts')">
                <ul class="divide-y divide-line px-4 pb-3 text-sm sm:px-4.5">
                    @forelse ($agreement->payouts->sortBy('created_at') as $payout)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <a href="{{ route('crm.investments.payouts', ['payout' => $payout->id]) }}" class="font-mono text-primary hover:underline">{{ $payout->number }}</a>
                            <span>{{ $payout->type->label() }} · <x-crm.money :amount="$payout->amount" :currency="false" /></span>
                            <x-crm.badge :tone="$payout->status->tone()">{{ $payout->status->label() }}</x-crm.badge>
                        </li>
                    @empty
                        <li class="py-2 text-ink-soft">{{ __('investments_ui.show.no_payouts') }}</li>
                    @endforelse
                </ul>
            </x-crm.panel-section>

            @if ($agreement->investor_note || $agreement->internal_note)
                <x-crm.panel-section name="investment-notes" :title="__('investments_ui.show.notes')">
                    <dl class="{{ $dl }}">
                        @if ($agreement->investor_note)<dt class="text-ink-soft">{{ __('investments_ui.fields.investor_note') }}</dt><dd class="break-words whitespace-pre-line">{{ $agreement->investor_note }}</dd>@endif
                        @if ($agreement->internal_note)<dt class="text-ink-soft">{{ __('investments_ui.fields.internal_note') }}</dt><dd class="break-words whitespace-pre-line">{{ $agreement->internal_note }}</dd>@endif
                    </dl>
                </x-crm.panel-section>
            @endif

            <x-crm.panel-section name="investment-history" :title="__('crm.documents.history')">
                <x-crm.status-timeline :history="$agreement->statusHistory" :statuses="$s" />
            </x-crm.panel-section>
        </x-slot:sections>

        @if ($agreement->status === $s::Cancelled)
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="note">{{ __('investments_ui.show.cancelled', ['reason' => $agreement->cancel_reason]) }}</div>
        @elseif ($agreement->status === $s::Closed)
            <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="note">{{ __('investments_ui.show.closed') }}</div>
        @elseif ($agreement->status === $s::RunOff)
            <div class="rounded-[11px] border border-line bg-info-bg px-4 py-3 text-sm text-info-fg" role="note" data-run-off-box>{{ __('investments_ui.show.run_off_box', ['date' => $agreement->run_off_next_settlement_on?->translatedFormat('j M Y') ?? '—']) }}</div>
        @endif

        @if ($editing)
            @include('livewire.crm.investments.partials.draft-form')
        @endif

        <section class="{{ $card }}" data-pool>
            <div class="{{ $cardHead }}"><h2 class="text-[15px] font-bold">{{ __('investments_ui.show.pool') }}</h2>
                <span class="text-[12.5px] text-ink-soft">{{ __('investments_ui.show.pool_hint') }}</span></div>
            @forelse ($agreement->purchaseOrders as $po)
                @php($poFigures = $figures->purchaseOrder($po))
                @php($locked = \App\Services\Investments\InvestmentPool::tagLocked($po))
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 text-sm last:border-b-0 sm:px-4.5" wire:key="pool-{{ $po->id }}">
                    <div class="min-w-0">
                        <a href="{{ route('crm.purchase-orders.show', $po) }}" class="font-mono font-semibold text-primary hover:underline">{{ $po->number }}</a>
                        @if ($locked)<x-crm.icon name="lock" :size="13" class="inline text-ink-soft" /><span class="sr-only">{{ __('investments_ui.po.locked_short') }}</span>@endif
                        <div class="text-[12.5px] text-ink-soft">{{ $po->company?->displayName() }} · {{ $po->status->label() }} · {{ __('investments_ui.show.receipts', ['approved' => $poFigures['approved'], 'total' => $poFigures['receipts']]) }}</div>
                    </div>
                    <x-crm.money :amount="$poFigures['cost']" class="font-semibold" />
                </div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.show.pool_empty') }}</p>
            @endforelse
            <div class="grid gap-1 border-t border-line bg-canvas px-4 py-3 text-[13px] sm:grid-cols-3 sm:px-4.5" data-pool-footer>
                <span>{{ __('investments_ui.show.pool_cost') }}: <b><x-crm.money :amount="$pool" /></b></span>
                <span>{{ __('investments_ui.columns.contributed') }}: <b><x-crm.money :amount="$contributed" /></b></span>
                <span>{{ __('investments_ui.columns.fraction') }}: <b>{{ $pool > 0 ? $pct(min(1, $contributed / $pool)) : '—' }}</b>@if ($pool > 0 && $contributed > $pool) {{ __('investments_ui.show.capped') }}@endif</span>
            </div>
        </section>

        <section class="{{ $card }}" data-contributions>
            <div class="{{ $cardHead }}"><h2 class="text-[15px] font-bold">{{ __('investments_ui.show.contributions') }}</h2>
                @can('manageContributions', $agreement)<a href="{{ route('crm.payments', ['f' => 'investor']) }}" class="text-[13px] text-primary hover:underline">{{ __('investments_ui.show.link_from_payments') }}</a>@endcan</div>
            @forelse ($agreement->contributions->sortBy('received_on') as $contribution)
                <div @class(['flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 text-sm last:border-b-0 sm:px-4.5', 'line-through opacity-70' => $contribution->cancelled_at]) wire:key="contribution-{{ $contribution->id }}">
                    <span>{{ $contribution->received_on->translatedFormat('j M Y') }} ·
                        @if ($contribution->payment)<a href="{{ route('crm.payments.show', $contribution->payment) }}" class="font-mono text-primary hover:underline">{{ $contribution->payment->number }}</a>@else{{ __('investments_ui.show.rolled_over', ['number' => $contribution->rolloverPayout?->number]) }}@endif
                        @if ($contribution->cancelled_at)<span class="text-bad-fg">· {{ __('investments.contributions.cancelled_in_1c') }}</span>@endif</span>
                    <x-crm.money :amount="$contribution->amount" class="font-semibold" />
                </div>
            @empty
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('investments_ui.show.contributions_empty') }}</p>
            @endforelse
        </section>

        @include('livewire.crm.investments.partials.carry-table', ['title' => __('investments_ui.show.carry_in'), 'items' => $this->carryIn, 'empty' => __('investments_ui.show.carry_in_empty'), 'key' => 'in'])
        @include('livewire.crm.investments.partials.carry-table', ['title' => __('investments_ui.show.carry_out'), 'items' => $this->carryOut, 'empty' => __('investments_ui.show.carry_out_empty'), 'key' => 'out'])

        @can('requestPayout', $agreement)
            @include('livewire.crm.investments.partials.payout-form')
        @endcan
    </x-crm.document-page>
</div>
