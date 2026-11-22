{{-- /crm/e-documents (S13b review §3): toolbar (search + chips), table (cards below 56rem of list width), rows open the e-document page. --}}
@php($chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center rounded-full border px-3 text-[12.5px] font-semibold sm:min-h-0 sm:py-1.5'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg'))
@php($chipLabel = fn (string $chip) => __("e_documents.list.chips.{$chip}").($chip !== 'all' ? ' · '.$this->chipCounts[$chip] : ''))
<div>
    <div class="mb-5">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.operations') }} / {{ __('crm.nav.e-documents') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('e_documents.list.title') }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-ink-soft">{{ __('e_documents.list.intro') }}</p>
    </div>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif

    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        <div class="flex flex-wrap items-center gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                    <x-crm.icon name="search" :size="14" />
                    <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('e_documents.list.search') }}" aria-label="{{ __('e_documents.list.search') }}"
                           class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                </div>
                <p @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
            </div>
            <select x-data x-on:change="$wire.choose($event.target.value)" aria-label="{{ __('crm.columns.status') }}"
                    class="min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base outline-none sm:hidden">
                @foreach (\App\Livewire\Crm\EDocuments\Index::CHIPS as $chipOption)
                    <option value="{{ $chipOption }}" @selected($chip === $chipOption)>{{ $chipLabel($chipOption) }}</option>
                @endforeach
            </select>
            <div class="hidden sm:contents">
                @foreach (\App\Livewire\Crm\EDocuments\Index::CHIPS as $chipOption)
                    <button type="button" wire:click="choose('{{ $chipOption }}')" wire:key="chip-{{ $chipOption }}" class="{{ $chipClass($chip === $chipOption) }}" aria-pressed="{{ $chip === $chipOption ? 'true' : 'false' }}" data-chip="{{ $chipOption }}">{{ $chipLabel($chipOption) }}</button>
                @endforeach
            </div>
        </div>

        @if ($this->documents->isEmpty())
            <div class="px-4 py-12 text-center" data-empty="{{ $chip }}">
                <x-crm.icon name="file" :size="28" class="mx-auto text-ink-soft" />
                <p class="mt-2 font-semibold">{{ __('e_documents.list.empty.'.($chip === 'unmatched' ? 'unmatched' : 'other')) }}</p>
                <p class="mt-1 text-sm text-ink-soft">{{ __('e_documents.list.empty_hint') }}</p>
            </div>
        @else
            <ul class="divide-y divide-line @4xl:hidden">
                @foreach ($this->documents as $document)
                    <li wire:key="edoc-card-{{ $document->id }}">
                        <a href="{{ route('crm.e-documents.show', $document) }}" class="flex items-center gap-3 px-3 py-3.5 active:bg-muted-bg">
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-mono text-[15px] font-semibold break-all text-primary">{{ $document->number }}</span>
                                    <x-crm.badge :tone="\App\Services\EDocuments\EDocumentDisplay::tone($document)">{{ $document->isTrackingStopped() ? __('e_documents.badge.stopped_short') : $document->status->label() }}</x-crm.badge>
                                </div>
                                <div class="mt-0.5 text-sm">{{ $document->type->label() }} · {{ $document->document_date?->format('d.m.Y') ?? '—' }}</div>
                                <div class="mt-0.5 truncate text-sm text-ink-soft">{{ $document->buyer_tax_id ?? '—' }} · {{ $document->company?->displayName() ?? $document->buyer_name ?? __('e_documents.list.no_company') }}</div>
                                <div class="mt-1 flex flex-wrap justify-between gap-x-3 text-sm">
                                    <b>@if ($document->total !== null)<x-crm.money :amount="$document->total" />@else—@endif</b>
                                    <span class="text-xs text-ink-soft">{{ $document->linkable ? \App\Services\EDocuments\EDocumentLinks::hostLabel($document->linkable) : __('e_documents.list.unmatched') }}</span>
                                </div>
                            </div>
                            <x-crm.icon name="chevron-right" :size="18" class="text-ink-soft" />
                        </a>
                    </li>
                @endforeach
            </ul>
            <div class="hidden @4xl:block">
                <table class="w-full table-fixed border-collapse text-[13px]">
                    <colgroup><col class="w-[15%]"><col class="w-[11%]"><col class="w-[9%]"><col class="w-[21%]"><col class="w-[12%]"><col class="w-[16%]"><col class="w-[16%]"></colgroup>
                    <thead><tr>
                        @foreach (['number', 'type', 'date', 'buyer', 'total', 'status', 'host'] as $column)
                            <th @class(['border-b border-line px-3 py-2.5 text-left text-xs font-semibold tracking-wide text-ink-soft uppercase', 'text-right' => $column === 'total']) wire:key="col-{{ $column }}">{{ __("e_documents.columns.{$column}") }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody>
                        @foreach ($this->documents as $document)
                            <tr wire:key="edoc-{{ $document->id }}" class="border-b border-line align-top last:border-b-0 hover:bg-canvas">
                                <td class="px-3 py-3"><a href="{{ route('crm.e-documents.show', $document) }}" class="font-mono font-semibold break-all text-primary hover:underline" data-e-document-link="{{ $document->id }}">{{ $document->number }}</a></td>
                                <td class="px-3 py-3 break-words">{{ $document->type->label() }}@if ($document->subtype !== \App\Enums\EDocumentSubtype::Original)<span class="block text-[12px] text-ink-soft">{{ $document->subtype->label() }}</span>@endif</td>
                                <td class="px-3 py-3 tabular-nums">{{ $document->document_date?->format('d.m.Y') ?? '—' }}</td>
                                <td class="px-3 py-3 break-words"><span class="font-mono">{{ $document->buyer_tax_id ?? '—' }}</span><span class="block text-ink-soft">{{ $document->company?->displayName() ?? $document->buyer_name ?? __('e_documents.list.no_company') }}</span></td>
                                <td class="px-3 py-3 text-right font-semibold">
                                    @if ($document->total !== null)<x-crm.money :amount="$document->total" :currency="false" />@else—@endif
                                    @if (($invoice = \App\Services\EDocuments\EDocumentDisplay::invoiceFor($document)) && \App\Services\EDocuments\EDocumentDisplay::amountDiffers($document, $invoice))
                                        <span class="mt-0.5 block text-[12px] font-normal text-warn-fg" data-amount-differs>{{ __('e_documents.amount_differs_short') }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    <x-crm.badge :tone="\App\Services\EDocuments\EDocumentDisplay::tone($document)" class="break-words">{{ $document->isTrackingStopped() ? __('e_documents.badge.stopped_short') : $document->status->label() }}</x-crm.badge>
                                    @if ($document->actionAt())<span class="mt-0.5 block text-[12px] text-ink-soft tabular-nums">{{ \App\Models\EDocument::formatTime($document->actionAt(), $document->action_date_only) }}</span>@endif
                                </td>
                                <td class="px-3 py-3 break-words">
                                    @if ($document->linkable)
                                        <span class="font-mono">{{ \App\Services\EDocuments\EDocumentLinks::hostLabel($document->linkable) }}</span>
                                        <span class="block text-[12px] text-ink-soft">{{ $document->link_source?->label() }}</span>
                                    @else
                                        <x-crm.badge tone="warn">{{ __('e_documents.list.unmatched') }}</x-crm.badge>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $this->documents->firstItem() ?? 0, 'to' => $this->documents->lastItem() ?? 0, 'total' => $this->documents->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->documents->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->documents->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>
</div>
