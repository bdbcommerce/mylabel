@php($user = auth()->user())
@php($js = fn ($value) => \Illuminate\Support\Js::from($value))
@php($qty = fn ($value) => \App\Services\Documents\OfferDocument::quantity($value))
@php($inputClass = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary aria-invalid:border-red-500 sm:min-h-9 sm:text-[13px]')
@php($items = $receipt->items->sortBy('line_no')->keyBy('purchase_order_item_id'))
@php($accepted = collect($lines)->sum(fn ($line) => is_numeric($line['qty_received']) ? (float) $line['qty_received'] : 0))
@php($serialNeed = collect($lines)->sum(fn ($line) => ($this->poItems[$line['purchase_order_item_id']]?->product?->is_serialized ?? false) && is_numeric($line['qty_received']) ? (int) $line['qty_received'] : 0))
@php($serialHave = collect($lines)->sum(fn ($line) => ($this->poItems[$line['purchase_order_item_id']]?->product?->is_serialized ?? false) ? count($line['serials']) : 0))
@php($serialIndexes = collect($lines)->keys()->filter(fn ($i) => $this->poItems[$lines[$i]['purchase_order_item_id']]?->product?->is_serialized ?? false)->values()->all())
@php($backdated = \App\Services\Documents\GoodsReceiptWorkflow::backdatedWarning($receipt))
@php($cancelReason = $receipt->statusHistory->last(fn ($entry) => $entry->to_status === 'cancelled' && $entry->from_status === 'posted')?->comment)
<div @if ($editing) data-guard-scope x-on:keydown.window.prevent.ctrl.s="$wire.save()" x-on:keydown.window.prevent.meta.s="$wire.save()" @endif>
    @if ($editing)
        <x-crm.unsaved-guard track-input sticky :title="__('purchasing.form.guard_title')" :body="__('purchasing.form.guard_body')"
                             :confirm="__('purchasing.form.guard_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.goods-receipts') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.goods-receipts') }}</a>
        <span aria-hidden="true">/</span>
        @if ($receipt->purchaseOrder && $user->can('view', $receipt->purchaseOrder))
            <a href="{{ route('crm.purchase-orders.show', $receipt->purchaseOrder) }}" class="inline-flex min-h-11 items-center font-mono hover:underline sm:min-h-0">{{ $receipt->purchaseOrder->number }}</a>
            <span aria-hidden="true">/</span>
        @endif
        <span class="font-mono">{{ $receipt->number }}</span>
    </nav>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" aria-live="polite">{{ $notice }}</div>
    @endif
    @if ($expenseWarnings !== [] && $money)
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-expense-warnings><ul class="list-disc pl-5">@foreach ($expenseWarnings as $warning)<li>{{ $warning }}</li>@endforeach</ul></div>
    @endif
    @php($pageErrors = collect($errors->getMessages())->reject(fn ($messages, $key) => str_starts_with($key, 'expense')))
    @if ($pageErrors->isNotEmpty())
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert" tabindex="-1" x-data x-init="$el.focus(); setTimeout(() => $el.focus(), 200)" data-error-summary>
            {{-- Review m3: after the confirm dialog hands focus back to Submit, the summary takes it. --}}
            <ul class="list-disc pl-5 [overflow-wrap:anywhere]">
                @foreach ($pageErrors as $key => $messages)
                    @php($link = \App\Livewire\Crm\Purchasing\GoodsReceipts\Show::errorTarget($key))
                    <li><a href="#{{ $link['target'] }}" class="underline" data-error-link="{{ $key }}"
                           x-on:click.prevent="{{ \Illuminate\Support\Js::from($link['dialog']) }} !== null && window.dispatchEvent(new CustomEvent('gr-open-line', { detail: {{ \Illuminate\Support\Js::from($link['dialog']) }} })); setTimeout(() => document.getElementById({{ \Illuminate\Support\Js::from($link['target']) }})?.focus(), 60)">{{ $messages[0] }}</a></li>
                @endforeach
            </ul>
        </div>
    @endif
    @if ($receipt->isReturned())
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-returned-comment><b>{{ __('purchasing.gr.returned_by') }}</b> {{ $receipt->return_comment }}</div>
    @endif
    @if ($receipt->isWaiting())
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-waiting-box>
            @php($days = (int) $receipt->submitted_at->copy()->setTimezone(config('app.timezone'))->startOfDay()->diffInDays(today()))
            <b>{{ trans_choice('purchasing.gr.waiting_since', $days, ['name' => $receipt->submitter?->name ?? '—', 'days' => $days, 'time' => $receipt->submitted_at->copy()->setTimezone(config('app.timezone'))->format('H:i'), 'date' => $receipt->submitted_at->translatedFormat('j M H:i')]) }}</b>
            @can('decide', $receipt) {{ __('purchasing.gr.waiting_box_admin') }} @else {{ __('purchasing.gr.waiting_box_read_only') }} @endcan
        </div>
    @endif
    @if ($receipt->status === \App\Enums\GoodsReceiptStatus::Cancelled)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-cancelled-alert>
            <b>{{ __('purchasing.gr.cancelled') }}</b> {{ $cancelReason }}
            @if ($receipt->needsManualOneCCancel())
                <span class="mt-1 block font-semibold" data-manual-1c>{{ __('purchasing.gr.cancel_in_1c', ['numbers' => collect([$receipt->external_1c_number])->merge($money ? $expenses->pluck('external_1c_number') : [])->filter()->implode(', ')]) }}</span>
            @endif
            @if ($money && ($never = $expenses->filter(fn ($expense) => blank($expense->external_1c_id)))->isNotEmpty())
                <span class="mt-1 block" data-never-in-1c>{{ __('purchasing.gr.expenses_never_in_1c', ['list' => $never->map(fn ($expense) => $expense->type->label().' '.\App\Services\Documents\OfferDocument::money($expense->amount))->implode(', ')]) }}</span>
            @endif
        </div>
    @endif
    @if ($backdated && $receipt->isDraft())
        <div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-backdated>{{ $backdated }}</div>
    @endif

    <x-crm.document-page storage-key="crm-gr-panel-open">
        <x-slot:title><span class="font-mono">{{ $receipt->number }}</span></x-slot:title>
        <x-slot:badges>@include('livewire.crm.purchasing.goods-receipts.partials.status-badge', ['receipt' => $receipt])</x-slot:badges>
        <x-slot:total>
            <span class="text-[13px] font-semibold" data-bar-summary>{{ __('purchasing.gr.bar', ['qty' => $qty($accepted)]) }}@if ($serialNeed > 0) · <span x-data x-text="{{ \Illuminate\Support\Js::from(__('purchasing.gr.serial_count', ['have' => '__HAVE__', 'need' => '__NEED__'])) }}.replace('__HAVE__', {{ \Illuminate\Support\Js::from($serialIndexes) }}.reduce((sum, i) => sum + ($wire.lines[i]?.serials?.length ?? 0), 0)).replace('__NEED__', {{ \Illuminate\Support\Js::from($serialIndexes) }}.reduce((sum, i) => sum + Math.floor(Number($wire.lines[i]?.qty_received) || 0), 0))" data-serial-count>{{ __('purchasing.gr.serial_count', ['have' => $serialHave, 'need' => $serialNeed]) }}</span>@endif</span>
        </x-slot:total>

        <x-slot:actions>
            @include('livewire.crm.purchasing.goods-receipts.partials.actions')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.purchasing.goods-receipts.partials.sections')
        </x-slot:sections>

        @include('livewire.crm.purchasing.goods-receipts.partials.lines')

        @if ($money && ($receipt->isWaiting() || ! $receipt->isDraft() || $expenses->isNotEmpty()))
            @include('livewire.crm.purchasing.goods-receipts.partials.expenses')
        @endif

        @if ($editing)
            <div class="sticky bottom-0 z-20 -mx-4 mt-2 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-sticky-bar>
                <span class="mr-auto text-[13px]">{{ __('purchasing.gr.bar', ['qty' => $qty($accepted)]) }}@if ($serialNeed > 0) · <span x-data x-text="{{ \Illuminate\Support\Js::from(__('purchasing.gr.serial_count', ['have' => '__HAVE__', 'need' => '__NEED__'])) }}.replace('__HAVE__', {{ \Illuminate\Support\Js::from($serialIndexes) }}.reduce((sum, i) => sum + ($wire.lines[i]?.serials?.length ?? 0), 0)).replace('__NEED__', {{ \Illuminate\Support\Js::from($serialIndexes) }}.reduce((sum, i) => sum + Math.floor(Number($wire.lines[i]?.qty_received) || 0), 0))" data-serial-count>{{ __('purchasing.gr.serial_count', ['have' => $serialHave, 'need' => $serialNeed]) }}</span>@endif</span>
                <button type="button" wire:click="save" wire:loading.attr="disabled" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:text-[13px]" data-action="save">
                    <x-crm.icon name="save" :size="15" /> {{ __('purchasing.actions.save') }}
                </button>
                <button type="button" data-action="submit" class="inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-dark sm:text-[13px]"
                        x-on:click="$store.confirm.ask({
                            title: {{ $js(__('purchasing.gr.submit_title', ['number' => $receipt->number])) }},
                            body: {{ $js(__('purchasing.gr.submit_body')) }},
                            summary: {{ $js([[__('purchasing.fields.received'), $qty($accepted)], [__('purchasing.fields.rejected'), $qty(collect($lines)->sum(fn ($line) => is_numeric($line['qty_rejected']) ? (float) $line['qty_rejected'] : 0))], [__('purchasing.gr.serials'), $serialHave.' / '.$serialNeed], [__('purchasing.fields.received_at'), $receivedAt === '' ? '—' : \Illuminate\Support\Carbon::parse($receivedAt)->translatedFormat('j M Y H:i')]]) }},
                            confirm: {{ $js(__('purchasing.actions.submit_receipt')) }},
                            busy: {{ $js(__('crm.confirm.working')) }},
                            tone: 'primary',
                            action: () => $wire.submitReceipt(),
                        })">
                    <x-crm.icon name="send" :size="15" /> {{ __('purchasing.actions.submit_receipt') }}
                </button>
            </div>
        @elseif ($receipt->isWaiting() && $user->can('decide', $receipt))
            <div class="sticky bottom-0 z-20 -mx-4 mt-2 flex flex-wrap items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-sticky-bar>
                @include('livewire.crm.purchasing.goods-receipts.partials.decide', ['bar' => true])
            </div>
        @endif
    </x-crm.document-page>

    @if ($expenseOpen && $user->can('manageExpenses', $receipt))
        @include('livewire.crm.purchasing.goods-receipts.partials.expense-dialog')
    @endif
</div>
