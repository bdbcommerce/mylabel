{{-- One e-document (S13b review §3): the operator's data on the left, link / unlink and history in the panel. --}}
@php($document = $eDocument)
@php($statusEnum = \App\Enums\EDocumentStatus::class)
@php($host = $document->linkable)
@php($canManage = auth()->user()->can('e-documents.manage'))
@php($invoice = \App\Services\EDocuments\EDocumentDisplay::invoiceFor($document))
@php($dl = 'grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-2.5 px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]')
<div>
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.e-documents') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.e-documents') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono break-all">{{ $document->number }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>
    @endif

    <x-crm.document-page storage-key="crm-e-document-panel-open">
        <x-slot:title><span class="font-mono break-all">{{ $document->number }}</span></x-slot:title>
        <x-slot:badges>
            <x-crm.badge :tone="\App\Services\EDocuments\EDocumentDisplay::tone($document)" data-status="{{ $document->status->value }}">{{ $document->isTrackingStopped() ? __('e_documents.status_stopped', ['days' => \App\Services\EDocuments\EDocumentSync::trackingDays()]) : $document->status->label() }}</x-crm.badge>
            @unless ($document->isLinked())<x-crm.badge tone="warn" data-unmatched>{{ __('e_documents.list.unmatched') }}</x-crm.badge>@endunless
            @if ($document->superseded_by_id)<x-crm.badge tone="muted" data-superseded>{{ __('e_documents.superseded') }}</x-crm.badge>@endif
        </x-slot:badges>
        <x-slot:total>@if ($document->total !== null)<x-crm.money :amount="$document->total" />@else<span class="text-ink-soft">—</span>@endif</x-slot:total>

        <x-slot:actions>
            @if ($document->isLinked() && $canManage)
                <x-crm.panel-action variant="danger" icon="close" :label="__('e_documents.unlink.action')" data-action="unlink"
                                    wire-action="unlinkDocument" :confirm-title="__('e_documents.unlink.title', ['number' => $document->number])"
                                    :confirm-body="__('e_documents.unlink.body', ['host' => $host ? \App\Services\EDocuments\EDocumentLinks::hostLabel($host) : '—'])"
                                    :confirm-label="__('e_documents.unlink.confirm')" :confirm-busy="__('crm.confirm.working')"
                                    confirm-reason="required" :confirm-reason-label="__('crm.confirm.reason')" />
            @elseif (! $document->isLinked())
                <p class="px-1 text-[13px] text-ink-soft">{{ $canManage ? __('e_documents.link.hint') : __('e_documents.link.view_only') }}</p>
            @endif
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="e-document-host" :title="__('e_documents.sections.host')">
                <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-host-section>
                    @if ($host)
                        @php($hostUrl = auth()->user()->can('view', $host) ? ($host instanceof \App\Models\Delivery ? route('crm.deliveries.show', $host) : route('crm.invoices.show', $host)) : null)
                        <p class="font-semibold">
                            {{ $host instanceof \App\Models\Delivery ? __('e_documents.host.delivery') : __('e_documents.host.invoice') }}:
                            @if ($hostUrl)<a href="{{ $hostUrl }}" class="font-mono text-primary hover:underline" data-host-link>{{ \App\Services\EDocuments\EDocumentLinks::hostLabel($host) }}</a>@else<span class="font-mono">{{ \App\Services\EDocuments\EDocumentLinks::hostLabel($host) }}</span>@endif
                        </p>
                        <p class="mt-0.5 text-ink-soft">{{ $document->link_source?->label() }}@if ($document->linker) · {{ $document->linker->name }}@endif @if ($document->linked_at) · {{ \App\Models\EDocument::formatTime($document->linked_at) }}@endif</p>
                        @foreach (\App\Services\EDocuments\EDocumentLinks::warnings($host) as $warning)
                            <p class="mt-1.5 rounded-[9px] bg-warn-bg px-3 py-2 text-[12.5px] text-warn-fg">{{ $warning }}</p>
                        @endforeach
                    @else
                        <p class="text-ink-soft">{{ __('e_documents.host.none') }}</p>
                    @endif
                </div>
            </x-crm.panel-section>
            <x-crm.panel-section name="e-document-history" :title="__('crm.documents.history')">
                <x-crm.status-timeline :history="$document->statusHistory" :statuses="$statusEnum" />
            </x-crm.panel-section>
        </x-slot:sections>

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="border-b border-line px-4 py-4 sm:px-4.5"><h2 class="text-[15px] font-bold">{{ __('e_documents.sections.operator') }}</h2></div>
            <dl class="{{ $dl }} pt-4" data-operator-details>
                <dt class="text-ink-soft">{{ __('e_documents.columns.type') }}</dt>
                <dd>{{ $document->type->label() }}@if ($document->subtype !== \App\Enums\EDocumentSubtype::Original) · {{ $document->subtype->label() }}@endif</dd>
                <dt class="text-ink-soft">{{ __('e_documents.columns.date') }}</dt>
                <dd class="tabular-nums">{{ $document->document_date?->format('d.m.Y') ?? '—' }}</dd>
                <dt class="text-ink-soft">{{ __('e_documents.columns.buyer') }}</dt>
                <dd class="break-words"><span class="font-mono">{{ $document->buyer_tax_id ?? '—' }}</span> · {{ $document->company?->displayName() ?? $document->buyer_name ?? __('e_documents.list.no_company') }}</dd>
                @if ($document->contract_number)
                    <dt class="text-ink-soft">{{ __('e_documents.fields.contract') }}</dt>
                    <dd class="break-words">{{ $document->contract_number }}@if ($document->contract_date) · {{ $document->contract_date->format('d.m.Y') }}@endif</dd>
                @endif
                <dt class="text-ink-soft">{{ __('e_documents.columns.total') }}</dt>
                <dd>
                    @if ($document->total !== null)<x-crm.money :amount="$document->total" />@else—@endif
                    @if ($invoice && \App\Services\EDocuments\EDocumentDisplay::amountDiffers($document, $invoice))
                        <span class="mt-0.5 block text-[12.5px] text-warn-fg" data-amount-differs>{{ __('e_documents.amount_differs', ['invoice' => $invoice->number ?? '—']) }}</span>
                    @endif
                </dd>
                <dt class="text-ink-soft">{{ __('e_documents.fields.operator') }}</dt>
                <dd class="break-words">{{ collect(array_keys($document->operator_refs ?? [$document->operator => true]))->map(fn ($op) => \App\Services\EDocuments\EDocumentDrivers::label($op))->implode(', ') }}@if ($document->operator_status) · <span class="text-ink-soft">{{ $document->operator_status }}</span>@endif</dd>
                <dt class="text-ink-soft">{{ __('e_documents.fields.sent') }}</dt>
                <dd class="tabular-nums">{{ \App\Models\EDocument::formatTime($document->sent_at) ?? '—' }}</dd>
                @if ($document->actionAt())
                    <dt class="text-ink-soft">{{ $document->status->label() }}</dt>
                    <dd class="tabular-nums" title="{{ __('e_documents.seen_in_crm', ['at' => \App\Models\EDocument::formatTime($document->last_checked_at) ?? '—']) }}">{{ \App\Models\EDocument::formatTime($document->actionAt(), $document->action_date_only) }}</dd>
                @endif
                @if ($document->rejection_reason)
                    <dt class="text-ink-soft">{{ __('e_documents.fields.rejection') }}</dt>
                    <dd class="break-words whitespace-pre-line" data-rejection>{{ $document->rejection_reason }}</dd>
                @endif
                @if ($document->supersededBy)
                    <dt class="text-ink-soft">{{ __('e_documents.superseded') }}</dt>
                    <dd><a href="{{ route('crm.e-documents.show', $document->supersededBy) }}" class="font-mono text-primary hover:underline">{{ $document->supersededBy->number }}</a></dd>
                @endif
                @if ($document->operator_url)
                    <dt class="text-ink-soft">{{ __('e_documents.fields.link') }}</dt>
                    <dd><a href="{{ $document->operator_url }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center gap-1 text-primary hover:underline sm:min-h-0">{{ __('e_documents.fields.open_at_operator') }} <x-crm.icon name="external" :size="13" /></a></dd>
                @endif
            </dl>
        </section>

        @if (! $document->isLinked() && $canManage)
            <section class="overflow-hidden rounded-[14px] border border-line bg-white" data-link-section>
                <div class="border-b border-line px-4 py-4 sm:px-4.5">
                    <h2 class="text-[15px] font-bold">{{ __('e_documents.link.title') }}</h2>
                    <p class="mt-0.5 text-[13px] text-ink-soft">{{ $document->type->linksToInvoices() ? __('e_documents.link.intro') : __('e_documents.link.intro_ttn') }}</p>
                </div>
                <div class="px-4 py-3 sm:px-4.5">
                    <label for="e-document-link-search" class="sr-only">{{ __('e_documents.link.search') }}</label>
                    <input id="e-document-link-search" type="search" wire:model.live.debounce.300ms="linkSearch" placeholder="{{ __('e_documents.link.search') }}"
                           class="min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base outline-none focus:border-primary sm:min-h-9 sm:max-w-sm sm:text-[13px]">
                </div>
                @if ($this->candidates->isEmpty())
                    <p class="px-4 pb-4 text-sm text-ink-soft sm:px-4.5" data-no-candidates>{{ blank($document->buyer_tax_id) ? __('e_documents.link.no_stir') : __('e_documents.link.no_candidates', ['stir' => $document->buyer_tax_id]) }}</p>
                @else
                    <ul class="divide-y divide-line border-t border-line">
                        @foreach ($this->candidates as $row)
                            @php($candidate = $row['host'])
                            <li wire:key="candidate-{{ $row['key'] }}" class="flex flex-wrap items-center gap-3 px-4 py-3 sm:px-4.5" data-candidate="{{ $row['key'] }}">
                                <div class="min-w-0 flex-1 text-sm sm:text-[13px]">
                                    <span class="font-semibold">{{ $row['kind'] === 'delivery' ? __('e_documents.host.delivery') : __('e_documents.host.invoice') }}</span>
                                    <span class="font-mono">{{ \App\Services\EDocuments\EDocumentLinks::hostLabel($candidate) }}</span>
                                    <x-crm.badge :tone="$candidate->status->tone()">{{ $candidate->status->label() }}</x-crm.badge>
                                    <span class="block text-ink-soft">1C: <span class="font-mono">{{ $candidate->external_1c_number ?? '—' }}</span> · {{ $candidate->company?->displayName() }}</span>
                                    @foreach ($row['warnings'] as $warning)<span class="mt-0.5 block text-[12.5px] text-warn-fg">{{ $warning }}</span>@endforeach
                                </div>
                                <button type="button" data-link="{{ $row['key'] }}"
                                        x-on:click="$store.confirm.ask(Object.assign({{ \Illuminate\Support\Js::from([
                                            'title' => __('e_documents.link.confirm_title', ['number' => $document->number]),
                                            'body' => __('e_documents.link.confirm_body', ['host' => \App\Services\EDocuments\EDocumentLinks::hostLabel($candidate)]),
                                            'confirm' => __('e_documents.link.confirm'),
                                            'busy' => __('crm.confirm.working'),
                                            'tone' => 'primary',
                                            'warnings' => $row['warnings'],
                                            'warningTitle' => $row['warnings'] === [] ? null : __('e_documents.link.warning_title'),
                                        ]) }}, { action: () => $wire.linkTo({{ \Illuminate\Support\Js::from($row['key']) }}) }))"
                                        class="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
                                    <x-crm.icon name="link" :size="14" /> {{ __('e_documents.link.action') }}
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </x-crm.document-page>
</div>
