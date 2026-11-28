{{--
    A ticket's panel sections (spec §4.3): Tafsilotlar · Tashrif (visits) · Smeta (paid) · Moliya (warnings only) ·
    Istisno (override, admin + technical service) · Hisob (paid) · Topshirish · 1C · Ichki izoh · Holatlar tarixi.
    $quick: details only (the quick view keeps the rest on the page).
--}}
@php($quick = $quick ?? false)
@php($user = auth()->user())
@php($tz = (string) config('app.timezone'))
@php($dt = fn ($at) => $at?->copy()->setTimezone($tz)->format('d.m.Y H:i'))

<x-crm.panel-section name="service-details" :title="__('service_ui.sections.details')">
    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="details">
        <dt class="text-ink-soft">{{ __('service_ui.fields.type') }}</dt><dd>{{ $ticket->type->label() }}</dd>
        <dt class="text-ink-soft">{{ __('service_ui.fields.client') }}</dt>
        <dd>
            @if ($ticket->company)
                @if ($user->can('view', $ticket->company))
                    <a href="{{ route('crm.clients.show', $ticket->company) }}" class="font-semibold text-primary hover:underline">{{ $ticket->company->displayName() }}</a>
                @else
                    <span class="font-semibold">{{ $ticket->company->displayName() }}</span>
                @endif
                @if ($ticket->manager)<span class="block text-[12.5px] text-ink-soft">{{ __('service_ui.fields.manager') }}: {{ $ticket->manager->name }}</span>@endif
            @else
                <span class="text-ink-soft">{{ __('service_ui.fields.no_client') }}</span>
            @endif
        </dd>
        @if ($ticket->contact)
            <dt class="text-ink-soft">{{ __($ticket->isOnSite() ? 'service_ui.fields.contact_visit' : 'service_ui.fields.contact') }}</dt>
            <dd>{{ $ticket->contact->name }}
                <span class="block text-[12.5px] text-ink-soft">
                    @if ($ticket->contact->phone)<a href="tel:{{ $ticket->contact->phone }}" class="text-primary hover:underline">{{ \App\Services\Settings\CompanyDetails::formatPhone($ticket->contact->phone) ?? $ticket->contact->phone }}</a> · @endif
                    {{ $ticket->contact->hasTelegram() ? __('service_ui.fields.telegram_yes') : __('service_ui.fields.telegram_no') }} · {{ __('service_ui.fields.language') }}: {{ $ticket->language ?? '—' }}
                </span>
            </dd>
        @endif
        <dt class="text-ink-soft">{{ __('service_ui.fields.billing') }}</dt>
        <dd><x-crm.billing-tag :billing="$ticket->billing" />
            @php([$warrantyText] = \App\Services\ServiceTickets\TicketView::warrantyResult($ticket->warranty_until_at_intake, $ticket->type))
            <span class="block text-[12.5px] text-ink-soft">{{ $warrantyText }} ({{ __('service_ui.fields.at_intake') }})</span>
            @if ($ticket->warranty_override_reason)<span class="block text-[12.5px] text-warn-fg">«{{ $ticket->warranty_override_reason }}»</span>@endif
        </dd>
        <dt class="text-ink-soft">{{ __('service_ui.fields.technician') }}</dt>
        <dd>{!! $ticket->technician ? e($ticket->technician->name) : '<span class="text-warn-fg">'.e(__('service_ui.list.unassigned')).'</span>' !!}</dd>
        <dt class="text-ink-soft">{{ __('service_ui.fields.opened') }}</dt>
        <dd>{{ $ticket->creator?->name ?? __('service_ui.list.system') }}<span class="block text-[12.5px] text-ink-soft">{{ $dt($ticket->created_at) }}</span></dd>
        @if ($ticket->sourceGoodsReceipt)
            <dt class="text-ink-soft">{{ __('service_ui.fields.source_receipt') }}</dt>
            <dd>@if ($user->can('view', $ticket->sourceGoodsReceipt))<a href="{{ route('crm.goods-receipts.show', $ticket->sourceGoodsReceipt) }}" class="font-mono text-primary hover:underline">{{ $ticket->sourceGoodsReceipt->number }}</a>@else<span class="font-mono">{{ $ticket->sourceGoodsReceipt->number }}</span>@endif</dd>
        @endif
        @if ($ticket->sourceLead)
            <dt class="text-ink-soft">{{ __('service_ui.fields.source_lead') }}</dt>
            <dd>@if ($ticket->sourceLead->isVisibleTo($user))<a href="{{ route('crm.leads.show', $ticket->sourceLead) }}" class="text-primary hover:underline">#{{ $ticket->sourceLead->id }}</a>@else #{{ $ticket->sourceLead->id }}@endif</dd>
        @endif
        @if ($ticket->resolution)
            <dt class="text-ink-soft">{{ __('service_ui.fields.resolution') }}</dt><dd>{{ $ticket->resolution->label($ticket->type) }}@if ($ticket->completed_at)<span class="block text-[12.5px] text-ink-soft">{{ $dt($ticket->completed_at) }}</span>@endif</dd>
        @endif
    </dl>
</x-crm.panel-section>

@if ($ticket->isOnSite())
    <x-crm.panel-section name="service-visit" :title="__('service_ui.sections.visit')">
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="visit">
            <dt class="text-ink-soft">{{ __('service_ui.fields.visit_time') }}</dt>
            <dd>{{ $dt($ticket->scheduled_at) ?? '—' }}
                @php($moves = $ticket->statusHistory->where('event', \App\Enums\DocumentHistoryEvent::Rescheduled)->count())
                @if ($moves > 0)<span class="block text-[12.5px] text-ink-soft">{{ trans_choice('service_ui.visit.moved', $moves, ['count' => $moves]) }}</span>@endif
            </dd>
            <dt class="text-ink-soft">{{ __('service_ui.fields.site_address') }}</dt>
            <dd class="break-words">{{ $ticket->site_address_text ?? '—' }}
                @if ($ticket->site_address_text)<a href="https://yandex.uz/maps/?text={{ urlencode($ticket->site_address_text) }}" target="_blank" rel="noopener" class="block text-[12.5px] text-primary hover:underline">{{ __('service_ui.visit.map') }}</a>@endif
            </dd>
            <dt class="text-ink-soft">{{ __('service_ui.close_visit.confirmed_by') }}</dt><dd>{{ $ticket->visit_confirmed_by ?? '—' }}</dd>
        </dl>
    </x-crm.panel-section>
@endif

@unless ($quick)
    @if ($ticket->isPaid())
        <x-crm.panel-section name="service-estimate" :title="__('service_ui.sections.estimate')">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="estimate">
                <dt class="text-ink-soft">{{ __('service_ui.estimate.sent') }}</dt>
                <dd>@if ($ticket->estimate_sent_at)<x-crm.money :amount="$ticket->estimate_total" /><span class="block text-[12.5px] text-ink-soft">{{ $dt($ticket->estimate_sent_at) }}</span>@else<span class="text-ink-soft">{{ __('service_ui.estimate.not_sent') }}</span>@endif</dd>
                <dt class="text-ink-soft">{{ __('service_ui.estimate.approved') }}</dt>
                <dd>@if ($ticket->approved_total !== null)<x-crm.money :amount="$ticket->approved_total" />
                        <span class="block text-[12.5px] text-ink-soft">{{ $ticket->estimateApprovedBy?->name ?? $ticket->estimate_approved_by_name ?? '—' }} · {{ $ticket->estimate_approval_method?->label() }} · {{ $dt($ticket->estimate_approved_at) }} · {{ __('service_ui.estimate.recorded_by', ['name' => $ticket->approvalRecorder?->name ?? '—']) }}</span>
                    @else<span class="text-ink-soft">—</span>@endif</dd>
            </dl>
        </x-crm.panel-section>

        @if ($ticket->company && ($warnings = \App\Livewire\Crm\Service\TicketDialogs::moneyWarnings($ticket)) !== [])
            <x-crm.panel-section name="service-money" :title="__('service_ui.sections.money')">
                <div class="mx-4 mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-3 py-2.5 text-[13px] text-warn-fg sm:mx-4.5" data-section="money">
                    <ul class="list-disc space-y-0.5 pl-4">@foreach ($warnings as $warning)<li>{{ $warning }}</li>@endforeach</ul>
                    <p class="mt-1">{{ __('service_ui.money.never_blocks') }}</p>
                </div>
            </x-crm.panel-section>
        @endif
    @endif

    @if ($ticket->overridden_at && (\Illuminate\Support\Facades\Gate::allows('admin-only') || $user->can('service-tickets.assign')))
        <x-crm.panel-section name="service-override" :title="__('service_ui.sections.override')">
            <div class="px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="override">
                <p>{{ $ticket->warranty_override_reason ? __('service_ui.override.billing', ['reason' => $ticket->warranty_override_reason]) : __('service_ui.override.lines') }}</p>
                <p class="mt-1 text-[12.5px] text-ink-soft">{{ $dt($ticket->overridden_at) }}</p>
                @if ($ticket->hasUnreviewedOverride())
                    @can('reviewOverride', $ticket)
                        <button type="button" class="mt-2 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg sm:min-h-9" x-on:click="{{ \App\Livewire\Crm\Service\TicketDialogs::reviewOverride($ticket) }}" data-action="review-override">{{ __('service_ui.override.confirm') }}…</button>
                    @endcan
                @else
                    <p class="mt-1 text-[12.5px] text-ok-fg">{{ __('service_ui.override.reviewed', ['name' => $ticket->overrideReviewer?->name ?? '—', 'date' => $dt($ticket->override_reviewed_at)]) }}</p>
                @endif
            </div>
        </x-crm.panel-section>
    @endif

    @if ($ticket->isPaid() && $user->can('client-invoices.view'))
        @php($invoice = $ticket->activeInvoice())
        <x-crm.panel-section name="service-invoice" :title="__('service_ui.sections.invoice')">
            <div class="px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="invoice">
                @if ($invoice)
                    @if ($invoice->isVisibleTo($user))<a href="{{ route('crm.invoices.show', $invoice) }}" class="font-mono font-semibold text-primary hover:underline">{{ $invoice->displayNumber() }}</a>@else<span class="font-mono">{{ $invoice->displayNumber() }}</span>@endif
                    <x-crm.badge :tone="$invoice->status->tone()">{{ $invoice->status->label() }}</x-crm.badge>
                    <span class="block text-[12.5px] text-ink-soft"><x-crm.money :amount="$invoice->total" /> · {{ __('service_ui.invoice.remaining') }} <x-crm.money :amount="$invoice->remaining()" /></span>
                @else
                    <p class="text-ink-soft">{{ __('service_ui.invoice.none') }}</p>
                @endif
            </div>
        </x-crm.panel-section>
    @endif

    @if (in_array($ticket->status, [\App\Enums\ServiceTicketStatus::Ready, \App\Enums\ServiceTicketStatus::Closed], true))
        <x-crm.panel-section name="service-handover" :title="__('service_ui.sections.handover')">
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="handover">
                <dt class="text-ink-soft">{{ __('service_ui.handover.ready') }}</dt><dd>{{ $dt($ticket->completed_at) ?? '—' }}</dd>
                @if ($ticket->handed_over_at)
                    <dt class="text-ink-soft">{{ __('service_ui.handover.recipient') }}</dt><dd>{{ $ticket->handed_over_to ?? '—' }}<span class="block text-[12.5px] text-ink-soft">{{ $dt($ticket->handed_over_at) }} · {{ $ticket->handedOverBy?->name }}</span></dd>
                @endif
                @php($slips = $ticket->attachments->where('kind', \App\Enums\AttachmentKind::HandoverSlip))
                @if ($slips->isNotEmpty())
                    <dt class="text-ink-soft">{{ __('service_ui.handover.photos') }}</dt>
                    <dd class="flex flex-wrap gap-2">@foreach ($slips as $slip)<a href="{{ route('crm.service-tickets.photos.show', [$ticket, $slip->id]) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center break-all text-primary hover:underline sm:min-h-0" data-slip-photo>{{ $slip->original_name }}</a>@endforeach</dd>
                @endif
            </dl>
            {{-- A photo of the signed slip may follow after the handover (logged, ≤ 3 in total; as delivery photos). --}}
            @if ($ticket->status === \App\Enums\ServiceTicketStatus::Closed && $ticket->handed_over_at && $ticket->type === \App\Enums\ServiceTicketType::Repair
                && $slips->count() < (int) config('crm.service.slip_photos.max', 3) && \Illuminate\Support\Facades\Gate::allows('frontDesk', $ticket))
                <div class="px-4 pb-4 sm:px-4.5" data-add-slip-photos>
                    @include('livewire.crm.service.tickets.partials.slip-photos', ['field' => 'morePhotos', 'picked' => $morePhotos ?? [], 'existing' => $slips->count(), 'save' => 'addSlipPhotos'])
                </div>
            @endif
        </x-crm.panel-section>
    @endif

    @php($hasParts = $ticket->items->contains(fn ($item) => $item->isGoods()))
    <x-crm.panel-section name="service-1c" :title="__('service_ui.sections.one_c')">
        <div class="px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-section="one-c">
            @if (! $hasParts)
                <p class="text-ink-soft">{{ __('service_ui.one_c.not_needed') }}</p>
            @elseif ($ticket->sync_state === null)
                <p class="text-ink-soft">{{ __('service_ui.one_c.on_close') }}</p>
            @else
                <x-crm.sync-badge :state="$ticket->sync_state" :awaiting-company="$ticket->awaitsCompanyInOneC()" />
                @if ($ticket->external_1c_number)<span class="ml-1 font-mono">{{ $ticket->external_1c_number }}</span>@endif
                @if ($ticket->synced_at)<span class="block text-[12.5px] text-ink-soft">{{ $dt($ticket->synced_at) }}</span>@endif
            @endif
        </div>
    </x-crm.panel-section>

    @if ($ticket->notes)
        <x-crm.panel-section name="service-notes" :title="__('service_ui.sections.notes')">
            <p class="px-4 pb-4 text-sm break-words whitespace-pre-line sm:px-4.5 sm:text-[13px]">{{ $ticket->notes }}</p>
        </x-crm.panel-section>
    @endif

    @include('livewire.crm.tasks.partials.mount', ['record' => $ticket])

    <x-crm.panel-section name="service-history" :title="__('crm.documents.history')">
        <x-crm.status-timeline :history="$ticket->statusHistory" :statuses="\App\Enums\ServiceTicketStatus::class" />
    </x-crm.panel-section>
@endunless
