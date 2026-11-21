{{--
    The invoice file from the intake group, opened on demand (spec §3.3): status call first, then the image / PDF from
    the CRM stream route. 410 gone (+ group message link), 413 / > 20 MB ("Open in Telegram"), 502 (Retry). Source strip
    below: group, time, poster (→ CRM user, a link only for users.manage), caption hint.
--}}
@php($files = $invoice->files)
@php($first = $files->first())
@php($telegramLink = \App\Livewire\Crm\Purchasing\SupplierInvoices\Show::messageLink($first?->telegram_chat_id, $first?->telegram_message_id))
@php($button = 'inline-flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-40 sm:size-9')
<section class="min-w-0 overflow-hidden rounded-[14px] border border-line bg-white" role="region" aria-label="{{ __('supplier_invoices.ui.file.region') }}" data-file-viewer>
    @if ($files->isEmpty())
        <p class="px-4 py-8 text-center text-sm text-ink-soft" data-no-file>{{ __('supplier_invoices.ui.file.none') }}</p>
    @else
        <div x-data="crmInvoiceFile({{ \Illuminate\Support\Js::from($files->values()->map(fn ($file, $i) => ['status' => route('crm.supplier-invoices.files.status', [$invoice, $file->id]), 'label' => __('supplier_invoices.ui.file.page_alt', ['page' => $i + 1])])) }}, {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.file.unreachable')) }})"
             x-on:keydown="keys($event)" tabindex="-1" class="outline-none" wire:ignore>
            <div class="flex flex-wrap items-center gap-1.5 border-b border-line px-3 py-2">
                @if ($files->count() > 1)
                    <button type="button" class="{{ $button }}" x-on:click="go(-1)" x-bind:disabled="index === 0" aria-label="{{ __('supplier_invoices.ui.file.prev') }}" title="{{ __('supplier_invoices.ui.file.prev') }}">‹</button>
                    <span class="text-[13px] tabular-nums" x-text="(index + 1) + ' / ' + pages.length"></span>
                    <button type="button" class="{{ $button }}" x-on:click="go(1)" x-bind:disabled="index === pages.length - 1" aria-label="{{ __('supplier_invoices.ui.file.next') }}" title="{{ __('supplier_invoices.ui.file.next') }}">›</button>
                @endif
                <span class="ml-auto"></span>
                <template x-if="state === 'ready' && mime !== 'application/pdf'">
                    <span class="contents">
                        <button type="button" class="{{ $button }}" x-on:click="zoomBy(-25)" aria-label="{{ __('supplier_invoices.ui.file.zoom_out') }}" title="{{ __('supplier_invoices.ui.file.zoom_out') }}">−</button>
                        <span class="w-12 text-center text-[13px] tabular-nums" x-text="zoom + '%'"></span>
                        <button type="button" class="{{ $button }}" x-on:click="zoomBy(25)" aria-label="{{ __('supplier_invoices.ui.file.zoom_in') }}" title="{{ __('supplier_invoices.ui.file.zoom_in') }}">+</button>
                        <button type="button" class="{{ $button }}" x-on:click="rotate()" aria-label="{{ __('supplier_invoices.ui.file.rotate') }}" title="{{ __('supplier_invoices.ui.file.rotate') }}">⟳</button>
                    </span>
                </template>
                <template x-if="state === 'ready'">
                    <a x-bind:href="url" target="_blank" rel="noopener" class="{{ $button }}" aria-label="{{ __('supplier_invoices.ui.file.new_tab') }}" title="{{ __('supplier_invoices.ui.file.new_tab') }}" data-file-new-tab>↗</a>
                </template>
            </div>
            <p class="sr-only" aria-live="polite" x-text="announce"></p>

            <div class="relative min-h-72 overflow-auto bg-canvas" x-ref="pane" x-on:resize.window="paneWidth = $refs.pane.clientWidth" style="touch-action: pinch-zoom; max-height: calc(100dvh - var(--spacing-topbar) - 9rem)">
                <div x-show="state === 'loading'" class="px-4 py-10 text-center text-sm text-ink-soft" role="status">
                    <b class="block text-ink">{{ __('supplier_invoices.ui.file.loading') }}</b>{{ __('supplier_invoices.ui.file.loading_hint') }}
                </div>
                <template x-if="state === 'ready' && mime !== 'application/pdf'">
                    {{-- Design review F3: the box is sized to the rotated image, which is centred in it (no overflow past the edges). --}}
                    <div class="p-2">
                        <div class="relative mx-auto" x-bind:style="boxStyle()">
                            <img x-bind:src="url" x-bind:alt="pages[index].label" x-on:load="measure($event)" class="absolute top-1/2 left-1/2 max-w-none origin-center"
                                 x-bind:style="imgStyle()">
                        </div>
                    </div>
                </template>
                <template x-if="state === 'ready' && mime === 'application/pdf'">
                    <div>
                        <iframe x-bind:src="url" class="hidden h-[70dvh] w-full border-0 sm:block" title="{{ __('supplier_invoices.ui.file.region') }}"></iframe>
                        <div class="px-4 py-8 text-center sm:hidden"><a x-bind:href="url" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center rounded-[9px] bg-primary px-4 font-semibold text-white">{{ __('supplier_invoices.ui.file.open_pdf') }}</a></div>
                    </div>
                </template>
                <div x-show="state === 'error'" class="px-4 py-8 text-sm" role="alert" data-file-error>
                    <b class="block" x-text="message"></b>
                    <p class="mt-1 text-ink-soft" x-show="reason === 'unavailable'">{{ __('supplier_invoices.ui.file.gone_hint') }}</p>
                    <p class="mt-1 text-ink-soft" x-show="reason === 'too_big'">{{ __('supplier_invoices.ui.file.too_big_hint') }}</p>
                    <p class="mt-1 text-ink-soft" x-show="reason === 'unreachable'">{{ __('supplier_invoices.ui.file.unreachable_hint') }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button type="button" x-show="reason === 'unreachable'" x-on:click="load()" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('supplier_invoices.ui.file.retry') }}</button>
                        @if ($telegramLink)
                            <a href="{{ $telegramLink }}" target="_blank" rel="noopener noreferrer" x-show="reason !== 'unreachable'" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]" data-open-in-telegram>{{ __('supplier_invoices.ui.file.open_in_telegram') }} ↗</a>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="border-t border-line px-3.5 py-2.5 text-[12.5px] text-ink-soft" data-source-strip>
        <x-crm.badge tone="info">{{ __('supplier_invoices.ui.source.group') }}</x-crm.badge>
        {{ $invoice->created_at?->translatedFormat('j M Y H:i') }}
        · {{ __('supplier_invoices.ui.source.sent_by') }} {{ $invoice->telegram_sender_name ?? '—' }}
        @if ($invoice->submitter)
            → {{ __('supplier_invoices.ui.source.crm') }}
            @if ($user->can('users.manage'))<a href="{{ route('crm.users.show', $invoice->submitter) }}" class="text-primary hover:underline">{{ $invoice->submitter->name }}</a>@else{{ $invoice->submitter->name }}@endif
        @endif
        @if ($telegramLink) · <a href="{{ $telegramLink }}" target="_blank" rel="noopener noreferrer" class="text-primary hover:underline">{{ __('supplier_invoices.ui.source.message') }} ↗</a>@endif
    </div>
</section>
