{{--
    One client invoice (S11 spec §3.2). Draft (admin, finance): due date / service ticks / note are edited in place
    (x-crm.unsaved-guard track-input sticky), sticky bar Save · Issue… (Ctrl/⌘+S saves). Everything else read-only.
--}}
@php($editable = $invoice->isDraft() && $this->canEdit)
<div data-guard-scope @if ($editable) x-data x-on:keydown.ctrl.s.window.prevent="$wire.save()" x-on:keydown.meta.s.window.prevent="$wire.save()" @endif>
    @if ($editable)
        <x-crm.unsaved-guard :dirty="$this->isDirty()" track-input sticky
                             :title="__('invoices.guard.title')" :body="__('invoices.guard.body')"
                             :confirm="__('invoices.guard.confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.invoices') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.invoices') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $invoice->displayNumber() }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror
    @error('dueDate')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" data-error-summary>
            <a href="#invoice-due-date" class="font-semibold underline" x-on:click.prevent="Alpine.$data(document.querySelector('.doc-page')).openPanel(false); $nextTick(() => document.getElementById('invoice-due-date')?.focus())">{{ $message }}</a>
        </div>
    @enderror

    <x-crm.document-page storage-key="crm-invoice-panel-open" :open-for-errors="$errors->has('dueDate')">
        <x-slot:title><span class="font-mono">{{ $invoice->displayNumber() }}</span></x-slot:title>

        <x-slot:badges>
            @include('livewire.crm.invoices.partials.badges', ['invoice' => $invoice])
        </x-slot:badges>

        <x-slot:total><x-crm.money :amount="$this->liveTotals['total']" data-bar-total /></x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.invoices.partials.actions', ['invoice' => $invoice, 'quick' => false])
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.invoices.partials.sections', ['invoice' => $invoice, 'quick' => false])
        </x-slot:sections>

        @if ($invoice->needsManualOneCCancel())
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-cancel-in-1c-banner>
                <b>{{ __('invoices.one_c.cancel_by_hand_title') }}</b> {{ __('invoices.one_c.cancel_by_hand_body', ['number' => $invoice->external_1c_number ?? $invoice->number]) }}
            </div>
        @endif

        @if ($annul = \App\Services\EDocuments\EDocumentDisplay::annulReminderFor($invoice))
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" role="note" data-annul-e-document-banner>
                <b>{{ __('e_documents.annul.title') }}</b> {{ __('e_documents.annul.body_'.$annul->status->value, ['type' => $annul->type->label(), 'number' => $annul->number]) }}
            </div>
        @endif

        <section class="overflow-hidden rounded-[14px] border border-line bg-white">
            <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-4 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('crm.documents.lines') }}</h2>
                <span class="ml-auto min-w-0 truncate text-[13px] text-ink-soft">{{ $invoice->company?->displayName() }}</span>
            </div>
            @include('livewire.crm.invoices.partials.lines', ['invoice' => $invoice, 'choices' => $editable ? $this->serviceChoices : null, 'services' => $services])
        </section>

        @if ($editable)
            <div class="sticky bottom-0 z-20 rounded-[14px] border border-line bg-white/95 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)] backdrop-blur sm:px-4.5"
                 role="region" aria-label="{{ __('invoices.bar_label') }}" data-sticky-bar>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <div class="min-w-0 flex-1 basis-full text-sm sm:basis-auto sm:text-[13px]">
                        <b class="tabular-nums"><x-crm.money :amount="$this->liveTotals['total']" /></b>
                        · {{ __('invoices.fields.due_short', ['date' => $dueDate !== '' ? \Illuminate\Support\Carbon::parse($dueDate)->translatedFormat('j M Y') : '—']) }}<br>
                        @if ($this->isDirty())
                            <span class="font-semibold text-warn-fg" data-unsaved>{{ __('crm.offer_editor.unsaved') }}</span>
                        @else
                            <span class="text-ink-soft">{{ __('invoices.actions.issue_hint') }}</span>
                        @endif
                    </div>
                    <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save,prepareIssue" data-action="save"
                            class="inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-70 sm:min-h-10 sm:flex-none sm:text-[13px]">
                        <x-crm.icon name="save" :size="16" /> {{ __('invoices.actions.save') }}
                    </button>
                    <button type="button" x-on:click="crmIssueInvoice($wire, $el)" data-action="issue-bar"
                            class="inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:opacity-70 sm:min-h-10 sm:flex-none sm:text-[13px]">
                        <x-crm.icon name="check" :size="16" /> {{ __('invoices.actions.issue') }}
                    </button>
                </div>
            </div>
        @endif
    </x-crm.document-page>
</div>
