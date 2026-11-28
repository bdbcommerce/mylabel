{{--
    The R7 re-approval guard reads the root's data-* attributes by id (QA M1): the Save button sits inside
    x-crm.document-page's own x-data, where $root / $el name .doc-page, not this element. The attributes follow every
    render. guardCommand (capture phase on the root): while unsaved lines would lift the total above the approved one,
    a panel / bar command asks the re-approval question instead of saving on the way (the server refuses it too).
--}}
<div id="service-ticket-page"
     x-data="{
         page() { return document.getElementById('service-ticket-page'); },
         save() {
             const root = this.page();
             if (root.dataset.reapprove === '1') {
                 $store.confirm.ask({ title: root.dataset.reapproveTitle, body: root.dataset.reapproveBody, confirm: root.dataset.reapproveConfirm, action: () => $wire.save() });

                 return;
             }
             $wire.save();
         },
         guardCommand(event) {
             const root = this.page();
             if (root.dataset.reapproveFirst !== '1') { return; }
             const button = event.target.closest('button[data-action]');
             if (! button || button.dataset.action === 'save' || ! button.closest('.doc-actions, [data-save-bar]')) { return; }
             event.preventDefault();
             event.stopImmediatePropagation();
             $store.confirm.ask({ title: root.dataset.reapproveTitle, body: root.dataset.reapproveCommandBody, confirm: root.dataset.reapproveConfirm, trigger: button, action: () => $wire.save() });
         },
     }"
     x-on:click.capture="guardCommand($event)"
     data-reapprove="{{ $this->editable && $this->wouldReapprove ? '1' : '0' }}"
     data-reapprove-first="{{ $reapproveFirst ? '1' : '0' }}"
     data-reapprove-title="{{ __('service_ui.reapproval.title') }}"
     data-reapprove-body="{{ __('service_ui.reapproval.body', ['approved' => \App\Services\Documents\OfferDocument::money((float) ($ticket->approved_total ?? 0)), 'total' => \App\Services\Documents\OfferDocument::money($this->preview['billable'])]) }}"
     data-reapprove-command-body="{{ __('service_ui.reapproval.command_body', ['approved' => \App\Services\Documents\OfferDocument::money((float) ($ticket->approved_total ?? 0)), 'total' => \App\Services\Documents\OfferDocument::money($this->preview['billable'])]) }}"
     data-reapprove-confirm="{{ __('service_ui.reapproval.confirm') }}"
     @if ($this->editable) x-on:keydown.window.prevent.ctrl.s="save()" x-on:keydown.window.prevent.meta.s="save()" @endif data-guard-scope>
    @if ($this->editable)
        <x-crm.unsaved-guard :dirty="$this->isDirty()" track-input sticky
                             :title="__('service_ui.guard.title')" :body="__('service_ui.guard.body')"
                             :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.service-tickets') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.service-tickets') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $ticket->number }}</span>
    </nav>

    @php($canPrintReceipt = $ticket->type === \App\Enums\ServiceTicketType::Repair && $ticket->company_id !== null && \Illuminate\Support\Facades\Gate::allows('print', $ticket))
    @if ($notice)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>
            <span class="min-w-0 break-words">{{ $notice }}</span>
            @if ($justOpened && $canPrintReceipt)
                <span class="flex flex-wrap gap-2" data-opened-print>
                    <a href="{{ route('crm.service-tickets.receipt', $ticket) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-2 rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark sm:min-h-9" data-action="opened-receipt-print">
                        <x-crm.icon name="printer" :size="16" /> {{ __('service_ui.create.print_receipt') }}
                    </a>
                    <a href="{{ route('crm.service-tickets.receipt', [$ticket, 'pdf' => 1]) }}" class="inline-flex min-h-11 items-center gap-2 rounded-[9px] border border-green-300 bg-white px-3 font-semibold text-ink hover:bg-muted-bg sm:min-h-9" data-guard-skip data-action="opened-receipt-pdf">
                        <x-crm.icon name="download" :size="16" /> {{ __('crm.offer_ui.pdf') }}
                    </a>
                </span>
            @endif
        </div>
    @endif
    @error('transition')
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>
    @enderror
    @if ($invoiceConflict)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $invoiceConflict }}</div>
    @endif
    @if ($ticket->company?->status === \App\Enums\CompanyStatus::Blocked)
        <div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" data-blocked>{{ __('service_ui.money.blocked_banner') }}</div>
    @endif

    <x-crm.document-page storage-key="crm-service-ticket-panel-open">
        <x-slot:title><span class="font-mono">{{ $ticket->number }}</span></x-slot:title>
        <x-slot:badges>@include('livewire.crm.service.tickets.partials.badges', ['ticket' => $ticket])</x-slot:badges>
        <x-slot:barExtra><x-crm.tasks-count :record="$ticket" /></x-slot:barExtra>
        {{-- Only the amount in the bar (QA M2: the bar slot never wraps); "mijoz toʻlaydi" and the approved sum live in
             the lines footer and the Smeta section. --}}
        <x-slot:total>
            @if ($ticket->isPaid())
                <span data-bar-total><x-crm.money :amount="$ticket->total" class="font-bold" /><span class="sr-only"> · {{ __('service_ui.bar.client_pays') }}</span></span>
            @else
                <span class="text-[13px] font-semibold text-ink-soft" data-bar-total>{{ $ticket->company_id === null && $ticket->isPreSale() ? __('service_ui.bar.no_client') : $ticket->billing->label() }}</span>
            @endif
        </x-slot:total>

        <x-slot:actions>
            {{-- Below 1100px the page banners sit under the drawer: the commands' result is repeated here. --}}
            @if ($notice)
                <p class="rounded-[11px] border border-green-200 bg-ok-bg px-3 py-2 text-[13px] text-ok-fg min-[1100px]:hidden" data-panel-notice>{{ $notice }}</p>
            @endif
            @error('transition')
                <p class="rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] text-bad-fg min-[1100px]:hidden" role="alert" data-panel-error>{{ $message }}</p>
            @enderror
            @include('livewire.crm.service.tickets.partials.actions', ['ticket' => $ticket, 'quick' => false, 'slipPhotos' => $slipPhotos, 'draft' => $draft, 'draftTotal' => $draftTotal, 'refusals' => $refusals])
            @include('livewire.crm.tasks.partials.add-action')
        </x-slot:actions>

        <x-slot:sections>
            @include('livewire.crm.service.tickets.partials.sections', ['ticket' => $ticket, 'quick' => false])
        </x-slot:sections>

        {{-- C4: the unit + fault strip --}}
        <section class="rounded-[14px] border border-line bg-white px-4 py-3.5 text-sm sm:px-4.5" data-unit-strip>
            <div class="grid gap-3 @container sm:grid-cols-2">
                <div class="min-w-0">
                    <div class="text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">
                        @if ($ticket->isOnSite()) {{ __('service_ui.strip.visit') }} @elseif ($ticket->isPreSale()) {{ __('service_ui.strip.pre_sale') }} @else {{ __('service_ui.strip.unit') }} @endif
                    </div>
                    @if ($ticket->equipment)
                        <p class="mt-0.5 font-semibold break-words">{{ $ticket->equipment->displayName() }}</p>
                        <p class="text-[12.5px] break-words text-ink-soft"><span class="font-mono">{{ $ticket->equipment->serial_number }}</span>
                            @can('equipment.view') · <a href="{{ route('crm.equipment.show', $ticket->equipment) }}" class="text-primary hover:underline">{{ __('service_ui.strip.unit_page') }}</a>@endcan
                            · {{ \App\Services\ServiceTickets\TicketView::warrantyResult($ticket->equipment->warranty_until, $ticket->type)[0] }}</p>
                    @elseif ($ticket->isOnSite())
                        <p class="mt-0.5 font-semibold">{{ $ticket->scheduled_at?->copy()->setTimezone(config('app.timezone'))->format('d.m.Y H:i') }} · {{ $ticket->technician?->name ?? __('service_ui.list.unassigned') }}</p>
                        <p class="text-[12.5px] break-words text-ink-soft">{{ $ticket->site_address_text }}</p>
                    @else
                        <p class="mt-0.5 text-ink-soft">{{ __('service_ui.strip.no_unit') }}</p>
                    @endif
                </div>
                @if ($ticket->isPreSale())
                    @if ($ticket->notes)
                        <div class="min-w-0">
                            <div class="text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ __('service_ui.create.what_to_check') }}</div>
                            <p class="mt-0.5 break-words whitespace-pre-line">{{ $ticket->notes }}</p>
                        </div>
                    @endif
                @else
                    <div class="min-w-0">
                        <div class="text-[11.5px] font-bold tracking-wide text-ink-soft uppercase">{{ $ticket->isOnSite() ? __('service_ui.fields.task') : __('service_ui.fields.fault') }}</div>
                        <p class="mt-0.5 break-words">{{ $ticket->reported_fault ?? '—' }}</p>
                        @if ($ticket->accessories || $ticket->intake_condition)
                            <p class="text-[12.5px] break-words text-ink-soft">{{ collect([$ticket->accessories ? __('service_ui.strip.with', ['items' => $ticket->accessories]) : null, $ticket->intake_condition ? __('service_ui.strip.condition', ['text' => $ticket->intake_condition]) : null])->filter()->implode(' · ') }}</p>
                        @endif
                    </div>
                @endif
            </div>
        </section>

        {{-- Diagnostika card --}}
        <section class="rounded-[14px] border border-line bg-white" data-diagnosis>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ $ticket->isPreSale() ? __('service_ui.diagnosis.title_test') : __('service_ui.diagnosis.title') }}</h2>
                <span class="text-[12.5px] text-ink-soft">{{ $ticket->company_id === null ? __('service_ui.diagnosis.hint_internal') : __('service_ui.diagnosis.hint') }}</span>
            </div>
            <div class="px-4 py-3 sm:px-4.5">
                @if ($this->editable)
                    <label for="diagnosis" class="sr-only">{{ __('service_ui.diagnosis.title') }}</label>
                    <textarea id="diagnosis" wire:model="diagnosis" rows="3" maxlength="5000" class="w-full rounded-lg border border-line bg-canvas px-3 py-2 text-base outline-none focus:border-primary sm:text-[13px]" @error('diagnosis') aria-invalid="true" aria-describedby="diagnosis-error" @enderror></textarea>
                    @error('diagnosis')<p id="diagnosis-error" class="mt-1 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror
                @else
                    <p class="text-sm break-words whitespace-pre-line sm:text-[13px]">{{ $ticket->diagnosis ?: '—' }}</p>
                @endif
            </div>
        </section>

        {{-- Lines: a table from 42rem of card width (header row, line number, unit next to the qty; the stock column from
             56rem, under the name before that), compact labelled cards below (design review M1). --}}
        @php($lockReason = \App\Services\ServiceTickets\TicketView::lockReason($ticket) ?? ($this->editable ? null : \App\Services\ServiceTickets\TicketView::readOnlyReason($ticket, auth()->user())))
        @php($paid = $ticket->isPaid())
        @php($cols = '@2xl:grid-cols-[1.5rem_minmax(0,1fr)_6.5rem_6rem_6.5rem_6.5rem_2.75rem] @4xl:grid-cols-[1.5rem_minmax(0,1fr)_6.5rem_6.5rem_7rem_6.5rem_8rem_2.75rem]')
        <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" data-lines>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('service_ui.lines.title') }}</h2>
                <span class="text-[12.5px] text-ink-soft" data-lines-hint>{{ $lockReason ?? __('service_ui.lines.hint') }}</span>
            </div>

            @error('lines')<div class="mx-4 mt-3 rounded-[11px] border border-red-200 bg-bad-bg px-3 py-2 text-sm text-bad-fg sm:mx-4.5" role="alert">{{ $message }}</div>@enderror

            @if ($this->editable)
                <div class="border-b border-line px-4 py-3 sm:px-4.5" data-guard-ignore
                     x-data="{ active: -1, options() { return [...$root.querySelectorAll('[role=option]')]; }, move(step) { const o = this.options(); if (! o.length) { return; } this.active = (this.active + step + o.length) % o.length; o[this.active].scrollIntoView({ block: 'nearest' }); } }">
                    <label for="line-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('service_ui.lines.add') }}</label>
                    <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary">
                        <x-crm.icon name="search" :size="14" />
                        <input id="line-search" type="search" autocomplete="off" wire:model.live.debounce.300ms="productSearch" role="combobox" aria-autocomplete="list" aria-controls="line-results"
                               aria-expanded="{{ \App\Services\Search\SearchTerm::isLongEnough($productSearch) ? 'true' : 'false' }}" x-bind:aria-activedescendant="active >= 0 ? 'line-option-' + active : null"
                               x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="if (active >= 0) { options()[active]?.click(); }" x-on:keydown.escape.prevent="$wire.set('productSearch', ''); active = -1"
                               placeholder="{{ __('service_ui.lines.add_placeholder') }}" class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                    </div>
                    @if (\App\Services\Search\SearchTerm::isLongEnough($productSearch))
                        <ul id="line-results" role="listbox" aria-label="{{ __('crm.offer_editor.results_label') }}" class="mt-2 max-h-80 divide-y divide-line overflow-y-auto rounded-[9px] border border-line data-stale:pointer-events-none data-stale:opacity-40" wire:loading.attr="data-stale" wire:target="productSearch">
                            @forelse ($this->productResults as $result)
                                <li id="line-option-{{ $loop->index }}" role="option" aria-selected="false" x-bind:aria-selected="(active === {{ $loop->index }}).toString()" wire:key="line-result-{{ $result['product']->id }}"
                                    wire:click="addProduct({{ $result['product']->id }})" x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                    class="flex min-h-11 cursor-pointer flex-wrap items-center justify-between gap-2 px-3 py-2 hover:bg-muted-bg" data-line-option>
                                    <span class="min-w-0"><x-crm.badge :tone="$result['kind'] === 'part' ? 'info' : 'violet'">{{ __('service.item_kinds.'.$result['kind']) }}</x-crm.badge>
                                        <span class="font-semibold">{{ $result['product']->name }}</span> <span class="font-mono text-xs text-ink-soft">{{ $result['product']->sku }}</span></span>
                                    <span class="text-[12.5px]"><x-crm.money :amount="$result['price']" />
                                        @if ($result['kind'] === 'part') · {{ __('service_ui.lines.in_stock', ['qty' => \App\Services\Documents\OfferDocument::quantity(max(0, $result['available']))]) }}@else · {{ __('service_ui.lines.service') }}@endif</span>
                                </li>
                            @empty
                                <li class="px-3 py-3 text-sm text-ink-soft" role="presentation">{{ __('crm.offers.form.no_products') }}</li>
                            @endforelse
                        </ul>
                    @endif
                </div>
            @endif

            @if ($lines === [])
                <x-crm.empty-state icon="products" :title="__('service_ui.lines.empty')" :hint="$this->editable ? __('service_ui.lines.empty_hint') : ($lockReason ?? __('service_ui.lines.empty_readonly'))" />
            @else
                <div class="hidden gap-2 border-b border-line bg-canvas px-4 py-2 text-[11.5px] font-semibold tracking-wide text-ink-soft uppercase @2xl:grid @2xl:items-center sm:px-4.5 {{ $cols }}" aria-hidden="true" data-lines-head>
                    <span>#</span>
                    <span>{{ __('service_ui.lines.columns.product') }}</span>
                    <span class="text-right">{{ __('service_ui.lines.columns.qty') }}</span>
                    <span class="text-right">{{ __('service_ui.lines.columns.price') }}</span>
                    <span class="text-right">{{ __('service_ui.lines.columns.amount') }}</span>
                    <span>{{ $paid ? __('service_ui.lines.columns.pays') : __('service_ui.lines.columns.billing') }}</span>
                    <span class="hidden @4xl:block">{{ __('service_ui.lines.columns.stock') }}</span>
                    <span class="sr-only">{{ __('service_ui.lines.columns.actions') }}</span>
                </div>
                <ul class="divide-y divide-line">
                    @foreach ($lines as $index => $line)
                        @php($item = $line['item_id'] ? $ticket->items->firstWhere('id', $line['item_id']) : null)
                        @php($qty = \App\Livewire\Crm\Service\Tickets\Show::qtyValue($line['qty']))
                        @php($amount = \App\Services\Documents\DocumentTotals::line($qty, is_numeric($line['unit_price']) ? $line['unit_price'] : 0, 0, $line['vat_rate'])['line_total'])
                        @php($unitLabel = \App\Models\Product::unitLabel($line['unit']))
                        @php($struck = $paid && ! $line['is_billable'])
                        @php($stock = view('livewire.crm.service.tickets.partials.line-stock', ['line' => $line, 'item' => $item, 'ticket' => $ticket, 'available' => $available, 'expected' => $expected])->render())
                        <li wire:key="line-{{ $line['item_id'] ?? 'new-'.$index }}" @class(['grid grid-cols-[minmax(0,1fr)_auto] gap-x-2 gap-y-2 px-4 py-3 sm:px-4.5 @2xl:items-center', $cols, 'bg-primary-light/40' => $highlight === $index, 'border-l-4 border-amber-400' => $item?->isShort()]) data-line="{{ $index }}">
                            <span class="hidden text-[12.5px] text-ink-soft tabular-nums @2xl:block" aria-hidden="true">{{ $index + 1 }}</span>
                            {{-- product (row 1 of the card, with ⋮) --}}
                            <div class="min-w-0">
                                <x-crm.badge :tone="$line['kind'] === 'part' ? 'info' : 'violet'">{{ __('service.item_kinds.'.$line['kind']) }}</x-crm.badge>
                                <span class="font-semibold break-words"><span class="sr-only">{{ $index + 1 }}. </span>{{ $line['name'] }}</span>
                                <span class="block font-mono text-[11.5px] text-ink-soft">{{ $line['sku'] }}@if ($line['price_source']) · {{ __('crm.documents.price_source.'.$line['price_source']) }}@endif</span>
                                @if ($line['non_billable_reason'])<span class="block text-[12px] text-warn-fg">{{ __('service_ui.lines.override', ['reason' => $line['non_billable_reason']]) }}</span>@endif
                                @if ($line['serialized'])
                                    @php($picked = $line['equipment_id'] ? ($item?->equipment ?? \App\Models\Equipment::query()->find($line['equipment_id'])) : null)
                                    <span @class(['block text-[12px]', 'text-ink-soft' => $picked, 'text-warn-fg' => ! $picked])>{{ $picked ? __('service_ui.lines.serial', ['serial' => $picked->serial_number]) : __('service_ui.lines.serial_missing') }}</span>
                                @endif
                                <div class="hidden text-[12px] @2xl:block @4xl:hidden" data-stock>{!! $stock !!}</div>
                            </div>
                            <div class="col-start-2 row-start-1 flex justify-end @2xl:col-start-auto @2xl:row-start-auto @2xl:order-last">
                                @if ($this->editable)
                                    <x-crm.row-menu :label="__('service_ui.lines.menu', ['line' => $index + 1])">
                                        <x-crm.row-menu-item x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('service_ui.lines.price_title', ['name' => $line['name']])) }}, body: {{ \Illuminate\Support\Js::from(__('service_ui.lines.price_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('crm.confirm.confirm')) }}, inputs: [{ name: 'price', label: {{ \Illuminate\Support\Js::from(__('service_ui.lines.price_label')) }}, value: {{ \Illuminate\Support\Js::from($line['manual'] ? $line['unit_price'] : '') }}, inputmode: 'numeric' }], action: (input) => $wire.setPrice({{ $index }}, input.inputs.price) })" data-action="price">{{ __('service_ui.lines.change_price') }}</x-crm.row-menu-item>
                                        @if ($line['serialized'])
                                            <x-crm.row-menu-item x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('service_ui.lines.serial_title', ['name' => $line['name']])) }}, confirm: {{ \Illuminate\Support\Js::from(__('crm.confirm.confirm')) }}, selects: [{ name: 'unit', label: {{ \Illuminate\Support\Js::from(__('service_ui.lines.serial_label')) }}, value: {{ \Illuminate\Support\Js::from((string) ($line['equipment_id'] ?? '')) }}, options: {{ \Illuminate\Support\Js::from([['value' => '', 'label' => '—'], ...($serialOptions[$index] ?? [])]) }} }], action: (input) => $wire.pickSerial({{ $index }}, input.selects.unit) })" data-action="serial">{{ __('service_ui.lines.pick_serial') }}</x-crm.row-menu-item>
                                        @endif
                                        <x-crm.row-menu-item danger wire:click="removeLine({{ $index }})" data-action="remove">{{ __('service_ui.lines.remove') }}</x-crm.row-menu-item>
                                    </x-crm.row-menu>
                                @endif
                            </div>
                            {{-- qty × price = amount (row 2 of the card; three cells in the table) --}}
                            <div class="col-span-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] @2xl:contents">
                                <div class="flex items-center gap-1.5 @2xl:justify-end">
                                    @if ($this->editable)
                                        <label for="line-qty-{{ $index }}" class="sr-only">{{ __('service_ui.lines.qty_label', ['line' => $index + 1]) }}</label>
                                        <input id="line-qty-{{ $index }}" type="text" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $index }}.qty" @disabled($line['equipment_id'] !== null)
                                               @class(['min-h-11 w-20 rounded-lg border bg-white px-2 text-right text-base outline-none focus:border-primary sm:min-h-9 sm:text-[13px] @2xl:w-full @2xl:min-w-0', 'border-line' => $qtyFits($line), 'border-red-500' => ! $qtyFits($line)])>
                                        <span class="text-ink-soft">{{ $unitLabel }}</span>
                                    @else
                                        <span class="tabular-nums">{{ \App\Services\Documents\OfferDocument::quantity($qty) }} {{ $unitLabel }}</span>
                                    @endif
                                </div>
                                <span class="text-ink-soft @2xl:hidden" aria-hidden="true">×</span>
                                <div class="tabular-nums text-ink-soft @2xl:text-right @2xl:text-ink"><span class="sr-only">{{ __('service_ui.lines.columns.price') }}: </span><x-crm.money :amount="(float) $line['unit_price']" :currency="false" /></div>
                                <span class="text-ink-soft @2xl:hidden" aria-hidden="true">=</span>
                                <div @class(['font-semibold tabular-nums @2xl:text-right', 'line-through text-ink-soft' => $struck]) data-line-amount><span class="sr-only">{{ __('service_ui.lines.columns.amount') }}: </span><x-crm.money :amount="$amount" :currency="false" /></div>
                            </div>
                            {{-- who pays + stock (row 3 of the card) --}}
                            <div class="col-span-2 flex flex-wrap items-center gap-x-3 gap-y-1 @2xl:contents">
                                <div>
                                    @if ($paid && $this->editable)
                                        @if ($line['is_billable'])
                                            <button type="button" class="inline-flex min-h-11 cursor-pointer items-center gap-1 rounded-full border border-primary bg-primary-light px-3 text-[12.5px] font-semibold text-primary-dark sm:min-h-8" aria-pressed="true"
                                                    aria-label="{{ __('service_ui.lines.billable_label', ['line' => $index + 1]) }}"
                                                    x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('service_ui.lines.not_billable_title', ['name' => $line['name']])) }}, body: {{ \Illuminate\Support\Js::from(__('service_ui.lines.not_billable_body')) }}, confirm: {{ \Illuminate\Support\Js::from(__('service_ui.lines.not_billable_confirm')) }}, reason: 'required', reasonLabel: {{ \Illuminate\Support\Js::from(__('service_ui.lines.not_billable_reason')) }}, action: (input) => $wire.setBillable({{ $index }}, false, input.reason) })"
                                                    data-action="not-billable"><span class="@2xl:hidden">{{ __('service_ui.lines.client_pays_full') }}</span><span class="hidden @2xl:inline">{{ __('service_ui.lines.client_pays') }}</span></button>
                                        @else
                                            <button type="button" wire:click="setBillable({{ $index }}, true)" class="inline-flex min-h-11 cursor-pointer items-center rounded-full border border-line bg-white px-3 text-[12.5px] font-semibold text-ink-soft sm:min-h-8" aria-pressed="false"
                                                    aria-label="{{ __('service_ui.lines.billable_label', ['line' => $index + 1]) }}" data-action="billable"><span class="@2xl:hidden">{{ __('service_ui.lines.not_paid_full') }}</span><span class="hidden @2xl:inline">{{ __('service_ui.lines.not_paid') }}</span></button>
                                        @endif
                                    @else
                                        <span class="text-[12.5px] font-semibold text-ink-soft">
                                            @if ($paid)
                                                <span class="@2xl:hidden">{{ $line['is_billable'] ? __('service_ui.lines.client_pays_full') : __('service_ui.lines.not_paid_full') }}</span><span class="hidden @2xl:inline">{{ $line['is_billable'] ? __('service_ui.lines.client_pays') : __('service_ui.lines.not_paid') }}</span>
                                            @else
                                                {{ $ticket->billing->label() }}
                                            @endif
                                        </span>
                                    @endif
                                </div>
                                <div class="text-[12px] @2xl:hidden @4xl:block" data-stock>{!! $stock !!}</div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line bg-canvas px-4 py-3 text-[13px] sm:px-4.5" data-lines-total>
                @if ($paid)
                    <span class="text-ink-soft">{{ trans_choice('service_ui.lines.count', count($lines), ['count' => count($lines)]) }}@if ($this->preview['free'] > 0) · {{ __('service_ui.lines.free_total', ['amount' => \App\Services\Documents\OfferDocument::money($this->preview['free'])]) }}@endif</span>
                    <span class="font-semibold">{{ __('service_ui.lines.client_total') }} <x-crm.money :amount="$this->preview['billable']" /> <span class="text-[11.5px] font-normal text-ink-soft">{{ __('service_ui.lines.vat_included', ['vat' => \App\Services\Documents\OfferDocument::money($this->preview['vat'])]) }}</span>
                        @if ($ticket->approved_total !== null)<span class="block text-right text-[11.5px] font-normal text-ink-soft">{{ __('service_ui.estimate.approved') }} {{ \App\Services\Documents\OfferDocument::money((float) $ticket->approved_total) }}</span>@endif</span>
                @else
                    <span class="text-ink-soft">{{ trans_choice('service_ui.lines.count', count($lines), ['count' => count($lines)]) }}</span>
                    <span class="font-semibold">{{ __('service_ui.lines.not_client_total', ['billing' => $ticket->billing->label()]) }} <x-crm.money :amount="$this->preview['free'] + $this->preview['billable']" /></span>
                @endif
            </div>
        </section>

        @if ($this->editable)
            <div class="sticky bottom-0 z-20 -mx-4 mt-2 flex flex-wrap items-center justify-between gap-3 border-t border-line bg-white px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:mx-0 sm:rounded-[14px] sm:border" data-save-bar>
                <span @class(['min-w-0 text-[13px]', 'font-semibold text-warn-fg' => $this->wouldReapprove, 'text-ink-soft' => ! $this->wouldReapprove]) aria-live="polite">
                    {{ $this->wouldReapprove ? __('service_ui.reapproval.bar', ['amount' => \App\Services\Documents\OfferDocument::money($this->preview['billable'] - (float) ($ticket->approved_total ?? 0))]) : ($this->isDirty() ? __('service_ui.save.dirty') : __('service_ui.save.clean')) }}
                </span>
                <div class="flex w-full flex-wrap gap-2 sm:w-auto">
                    <button type="button" x-on:click="save()" wire:loading.attr="disabled" class="inline-flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg disabled:opacity-60 sm:min-h-10 sm:flex-none sm:text-[13px]" data-action="save">
                        {{ $this->wouldReapprove ? __('service_ui.reapproval.save') : __('service_ui.save.button') }}
                    </button>
                    @include('livewire.crm.service.tickets.partials.bar-command', ['ticket' => $ticket, 'draft' => $draft, 'draftTotal' => $draftTotal, 'refusals' => $refusals])
                </div>
            </div>
        @endif
    </x-crm.document-page>
</div>
