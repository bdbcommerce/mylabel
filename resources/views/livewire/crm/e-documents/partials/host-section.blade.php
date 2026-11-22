{{--
    "E-hujjatlar" panel section of a delivery or client invoice (S13b review §4, §7): every e-document found for it,
    newest first (an invoice also lists its delivery's), with its own status, the client's action time (operator time,
    Tashkent; date only when the operator gives no time), rejection text, replaced / tracking-stopped flags. Totals and
    the "amount differs" note only on the invoice page and only for e-documents.view (never on delivery screens).
    "Check now" for e-documents.manage on the page (not the quick view) while something is still waiting.
    $host, $quick.
--}}
@php($quick = $quick ?? false)
@php($user = auth()->user())
@php($documents = \App\Services\EDocuments\EDocumentSync::documentsOf($host)->sortByDesc(fn ($document) => ($document->sent_at ?? $document->created_at)?->format('YmdHis').$document->id)->values())
@php($isInvoice = $host instanceof \App\Models\ClientInvoice)
@php($seesMoney = $isInvoice && $user->can('e-documents.view'))
@php($waiting = $documents->where('status', \App\Enums\EDocumentStatus::Waiting)->isNotEmpty())

<x-crm.panel-section name="{{ $isInvoice ? 'invoice' : 'delivery' }}-e-documents" :title="__('e_documents.sections.panel')">
    <div class="px-4 pt-1 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-e-documents-section>
        @if ($documents->isEmpty())
            <p class="text-ink-soft" data-e-documents-none>{{ __('e_documents.panel.none') }}</p>
        @else
            <ul class="flex flex-col gap-2.5">
                @foreach ($documents as $document)
                    <li wire:key="e-doc-{{ $document->id }}" @class(['opacity-70' => ! $document->is_current]) data-e-document="{{ $document->id }}">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-semibold">{{ $document->type->label() }}</span>
                            @if ($user->can('e-documents.view'))
                                <a href="{{ route('crm.e-documents.show', $document) }}" class="font-mono break-all text-primary hover:underline">{{ $document->number }}</a>
                            @else
                                <span class="font-mono break-all">{{ $document->number }}</span>
                            @endif
                            <x-crm.badge :tone="\App\Services\EDocuments\EDocumentDisplay::tone($document)">{{ $document->isTrackingStopped() ? __('e_documents.status_stopped', ['days' => \App\Services\EDocuments\EDocumentSync::trackingDays()]) : $document->status->label() }}</x-crm.badge>
                            @if ($document->subtype !== \App\Enums\EDocumentSubtype::Original)<x-crm.badge tone="muted">{{ $document->subtype->label() }}</x-crm.badge>@endif
                            @if ($document->superseded_by_id)<x-crm.badge tone="muted">{{ __('e_documents.superseded') }}</x-crm.badge>@endif
                        </div>
                        <p class="mt-0.5 text-[12.5px] text-ink-soft">
                            @if ($document->actionAt())
                                <span title="{{ __('e_documents.seen_in_crm', ['at' => \App\Models\EDocument::formatTime($document->last_checked_at) ?? '—']) }}" class="tabular-nums" data-action-at>{{ $document->status->label() }}: {{ \App\Models\EDocument::formatTime($document->actionAt(), $document->action_date_only) }}</span>
                            @else
                                {{ __('e_documents.fields.sent') }}: <span class="tabular-nums">{{ \App\Models\EDocument::formatTime($document->sent_at) ?? '—' }}</span>
                            @endif
                            @if ($isInvoice && $document->linkable_type === 'delivery') · {{ __('e_documents.panel.from_delivery') }}@endif
                        </p>
                        @if ($document->rejection_reason)
                            <p class="mt-1 rounded-[9px] bg-bad-bg px-3 py-2 text-[12.5px] break-words text-bad-fg" data-rejection>{{ $document->rejection_reason }}</p>
                        @endif
                        @if ($seesMoney && $document->total !== null)
                            <p class="mt-0.5 text-[12.5px]">{{ __('e_documents.columns.total') }}: <x-crm.money :amount="$document->total" /></p>
                            @if ($document->is_current && \App\Services\EDocuments\EDocumentDisplay::amountDiffers($document, $host))
                                <p class="mt-0.5 text-[12.5px] text-warn-fg" data-amount-differs>{{ __('e_documents.amount_differs', ['invoice' => $host->number ?? '—']) }}</p>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if (! $quick && $waiting && $user->can('e-documents.manage') && app(\App\Services\EDocuments\EDocumentDrivers::class)->isConfigured())
            <button type="button" wire:click="checkEDocumentsNow" wire:loading.attr="disabled" wire:target="checkEDocumentsNow" data-action="check-e-documents"
                    class="mt-3 inline-flex min-h-11 w-full cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border border-line bg-white px-3 font-semibold hover:bg-muted-bg disabled:opacity-60 sm:min-h-9">
                <x-crm.icon name="sync" :size="15" /> {{ __('e_documents.check.action') }}
            </button>
            <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('e_documents.check.hint') }}</p>
        @endif
    </div>
</x-crm.panel-section>
