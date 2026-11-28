{{--
    Tender page (S15 spec screens 4, 5): x-crm.document-page, panel closed by default (crm-tender-panel-open). Left =
    banners → Taklif card → Fayllar card (D9); panel = next step, commands, details, tasks, history. Phones: the
    primary next command is repeated in the Taklif card (D10).
--}}
@php($S = \App\Enums\TenderStatus::class)
@php($O = \App\Enums\OfferStatus::class)
@php($D = \App\Livewire\Crm\Tenders\TenderDialogs::class)
@php($V = \App\Services\Tenders\TenderView::class)
@php($viewer = auth()->user())
@php($lostLabel = $tender->lost_reason === \App\Enums\TenderLostReason::Other ? $tender->lost_reason_text : $tender->lost_reason?->label())
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.tenders') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.tenders') }}</a>
        <span aria-hidden="true">/</span>
        <span @class(['font-mono' => filled($tender->external_ref)])>{{ $tender->key() }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>
    @endif

    <x-crm.document-page storage-key="crm-tender-panel-open">
        <x-slot:title><span @class(['font-mono' => filled($tender->external_ref)])>{{ $tender->key() }}</span></x-slot:title>
        @if (filled($tender->external_ref))
            <x-slot:subtitle>{{ $tender->title }}</x-slot:subtitle>
        @endif

        <x-slot:badges>
            <x-crm.badge :tone="$tender->status->tone()">{{ $tender->status->label() }}</x-crm.badge>
            @foreach ($flags as [$flagLabel, $flagTone])
                <x-crm.badge :tone="$flagTone">{{ $flagLabel }}</x-crm.badge>
            @endforeach
        </x-slot:badges>

        <x-slot:barExtra>
            @if ($tender->status === $S::Preparing && $tender->deadline_at)
                <span @class(['text-[13px] font-semibold tabular-nums', 'text-bad-fg' => $deadlineFlag && $deadlineFlag[1] === 'bad', 'text-warn-fg' => $deadlineFlag && $deadlineFlag[1] === 'warn', 'text-ink-soft' => ! $deadlineFlag]) data-deadline-line>
                    {{ $tender->deadline_at->lte(now())
                        ? __('tenders_ui.page.deadline_passed_line', ['date' => $V::moment($tender->deadline_at, false)])
                        : __('tenders_ui.page.deadline_line', ['date' => $V::moment($tender->deadline_at, false), 'left' => $V::span($tender->deadline_at)]) }}
                </span>
            @endif
            <x-crm.tasks-count :record="$tender" />
        </x-slot:barExtra>

        <x-slot:total>
            @if ($tender->amount !== null)
                <span data-bar-total><x-crm.money :amount="$tender->amount" class="font-bold" /><span class="sr-only text-right text-[11px] font-normal text-ink-soft sm:not-sr-only sm:block">{{ __('tenders_ui.page.amount_sub') }}</span></span>
            @else
                <span class="text-[13px] font-semibold text-ink-soft" data-bar-total>{{ __('tenders_ui.page.no_amount') }}</span>
            @endif
        </x-slot:total>

        <x-slot:actions>
            @if ($notice)
                <p class="rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2 text-[13px] text-ok-fg min-[1100px]:hidden" data-panel-notice>{{ $notice }}</p>
            @endif
            @include('livewire.crm.tenders.partials.actions')
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="tender-details" :title="__('tenders_ui.page.details')">
                <dl class="grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-tender-details>
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.client') }}</dt>
                    <dd class="break-words">
                        @if ($tender->company && $viewer->can('view', $tender->company))
                            <a href="{{ route('crm.clients.show', $tender->company) }}" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-0">{{ $tender->company->displayName() }}</a>
                        @else
                            {{ $tender->company?->displayName() }}
                        @endif
                        @if ($tender->company?->tax_id)<span class="block text-[12.5px] text-ink-soft">{{ __('tenders_ui.list.stir', ['tin' => $tender->company->tax_id]) }}</span>@endif
                    </dd>
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.platform') }}</dt>
                    <dd class="break-words">{{ $tender->platform ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.lot') }}</dt>
                    <dd class="font-mono break-all">{{ $tender->external_ref ?? '—' }}</dd>
                    @if (filled($tender->external_ref))
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.title') }}</dt>
                        <dd class="break-words">{{ $tender->title }}</dd>
                    @endif
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.deadline') }}</dt>
                    <dd class="tabular-nums">{{ $V::moment($tender->deadline_at) }}<span class="block text-[12.5px] text-ink-soft">{{ __('tenders_ui.fields.tashkent') }}</span></dd>
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.amount_short') }}</dt>
                    <dd>@if ($tender->amount !== null)<x-crm.money :amount="$tender->amount" /><span class="block text-[12.5px] text-ink-soft">{{ __('tenders_ui.fields.amount_sub') }}</span>@else — @endif</dd>
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.manager') }}</dt>
                    <dd class="break-words">
                        {{ $tender->manager?->name ?? '—' }}
                        @can('reassign', $tender)
                            <button type="button" x-on:click="{{ $D::reassign($tender, $offer, $stamp) }}" data-action="reassign"
                                    class="ml-1 inline-flex min-h-11 cursor-pointer items-center text-[12.5px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('tenders_ui.reassign.button') }}</button>
                        @endcan
                    </dd>
                    <dt class="text-ink-soft">{{ __('tenders_ui.fields.creator') }}</dt>
                    <dd class="break-words">{{ $tender->creator?->name ?? '—' }}<span class="block text-[12.5px] text-ink-soft">{{ $V::moment($tender->created_at) }}</span></dd>
                    @if (filled($tender->portal_contract_ref))
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.portal_ref_short') }}</dt>
                        <dd class="font-mono break-all">{{ $tender->portal_contract_ref }}</dd>
                    @endif
                    @if ($tender->status === $S::Lost)
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.lost_reason') }}</dt>
                        <dd class="break-words">{{ $lostLabel ?? '—' }}</dd>
                        @if (filled($tender->winner_name) || $tender->winner_price !== null)
                            <dt class="text-ink-soft">{{ __('tenders_ui.fields.winner') }}</dt>
                            <dd class="break-words">{{ $tender->winner_name ?? '—' }}@if ($tender->winner_price !== null)<span class="block text-[12.5px] text-ink-soft"><x-crm.money :amount="$tender->winner_price" /></span>@endif</dd>
                        @endif
                    @endif
                    @if ($tender->status === $S::Cancelled && filled($tender->cancel_reason))
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.cancel_reason') }}</dt>
                        <dd class="break-words">{{ $tender->cancel_reason }}</dd>
                    @endif
                    @if (filled($tender->notes))
                        <dt class="text-ink-soft">{{ __('tenders_ui.fields.notes') }}</dt>
                        <dd class="break-words whitespace-pre-line">{{ $tender->notes }}</dd>
                    @endif
                </dl>
            </x-crm.panel-section>

            <livewire:crm.tasks.record-tasks :host-type="$tender->getMorphClass()" :host-id="(string) $tender->id" wire:key="record-tasks-tender-{{ $tender->id }}" />

            <x-crm.panel-section name="tender-history" :title="__('tenders_ui.page.history')">
                <ol class="space-y-3 px-4 py-4 sm:px-4.5" data-tender-history>
                    @foreach ($tender->statusHistory as $entry)
                        @php([$line, $detail, $tone] = $V::historyLine($entry, $names))
                        <li wire:key="tender-history-{{ $entry->id }}" class="flex gap-3 text-sm sm:text-[13px]">
                            <span @class(['mt-1.5 size-2 flex-none rounded-full', 'bg-primary' => $tone === 'info', 'bg-amber-500' => $tone === 'warn', 'bg-green-600' => $tone === 'ok', 'bg-red-500' => $tone === 'bad', 'bg-slate-300' => ! in_array($tone, ['info', 'warn', 'ok', 'bad'], true)])></span>
                            <div class="min-w-0">
                                <p class="font-semibold break-words">{{ $line }}</p>
                                @if ($detail)<p class="break-words text-ink-soft">{{ $detail }}</p>@endif
                                <p class="text-[12px] text-ink-soft">{{ $names[$entry->user_id] ?? __('tenders_ui.history.system') }} · {{ $V::moment($entry->created_at) }}</p>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </x-crm.panel-section>
        </x-slot:sections>

        {{-- Banners (spec §4.3, in this order) --}}
        @if ($acceptedOrder)
            <div class="rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-banner="accepted">
                <p>{{ __('tenders_ui.page.banner_accepted', ['order' => $acceptedOrder->number]) }}</p>
                @if ($editor && $tender->status === $S::Submitted && $refusals['won'] === null)
                    <button type="button" x-on:click="{{ $D::won($tender, $offer, $liveOrder, $stamp) }}" data-action="won-banner"
                            class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark sm:min-h-9 sm:text-[13px]">{{ __('tenders_ui.page.banner_accepted_action') }}</button>
                @endif
            </div>
        @endif
        @if (! $tender->isFinal() && $offer && ! $offer->trashed() && $offer->status === $O::Rejected)
            @php($rejection = $offer->statusHistory()->whereNull('event')->where('to_status', $O::Rejected->value)->with('user:id,name')->latest('id')->first())
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-banner="rejected">
                {{ __('tenders_ui.page.banner_rejected', ['offer' => $offer->number, 'who' => $rejection?->user?->name ?? '—', 'date' => $rejection?->created_at?->format('d.m.Y') ?? '—']) }}
            </div>
        @endif
        @if ($tender->status === $S::Won && $order && ($order->trashed() || $order->status === \App\Enums\OrderStatus::Cancelled))
            @php($cancellation = $order->statusHistory()->whereNull('event')->where('to_status', \App\Enums\OrderStatus::Cancelled->value)->with('user:id,name')->latest('id')->first())
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-banner="order-cancelled">
                {{ __('tenders_ui.page.banner_order_cancelled', ['order' => $order->number, 'date' => $cancellation?->created_at?->format('d.m.Y') ?? '—', 'who' => $cancellation?->user?->name ?? '—', 'reason' => $cancellation?->comment ?? '—']) }}
            </div>
        @endif
        @if ($viewer->hasRole('admin') && \App\Services\Tenders\TenderQueues::isManagerInactive($tender))
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-banner="manager-inactive">
                {{ __('tenders_ui.page.banner_manager_inactive', ['name' => $tender->manager?->name ?? '—']) }}
            </div>
        @endif
        @if ($tender->status === $S::Preparing && $tender->deadline_at?->lte(now()))
            <div class="rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-banner="deadline-passed">
                {{ __('tenders_ui.page.banner_deadline_passed', ['date' => $V::moment($tender->deadline_at, false)]) }}
            </div>
        @endif
        @if ($tender->status === $S::Lost)
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft" data-banner="lost">
                {{ __('tenders_ui.page.banner_lost', ['reason' => $lostLabel ?? '—']) }}@if (filled($tender->winner_name)) {{ __('tenders_ui.page.banner_lost_winner', ['name' => $tender->winner_name]) }}@if ($tender->winner_price !== null), <x-crm.money :amount="$tender->winner_price" />@endif.@endif
            </div>
        @elseif ($tender->status === $S::Cancelled)
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft" data-banner="cancelled">{{ __('tenders_ui.page.banner_cancelled', ['reason' => $tender->cancel_reason ?? '—']) }}</div>
        @endif

        @include('livewire.crm.tenders.partials.offer-card')
        @include('livewire.crm.tenders.partials.files')
    </x-crm.document-page>
</div>
