@php($unit = $equipment)
@php($user = auth()->user())
@php($manage = $this->canManage())
@php($input = 'min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base outline-none focus:border-primary sm:min-h-10 sm:text-[13px]')
@php($label = 'mb-1 block text-sm font-semibold sm:text-[13px]')
@php($J = fn ($value) => \Illuminate\Support\Js::from($value))
<div>
    {{-- An open inline edit card counts as unsaved (as the S8 company card). --}}
    @if ($editing !== null)
        <x-crm.unsaved-guard :dirty="true" :title="__('service_ui.guard.title')" :body="__('service_ui.guard.body')"
                             :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif
    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.equipment') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.equipment') }}</a> <span aria-hidden="true">/</span>
    </nav>

    <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h1 class="font-mono text-[22px] font-bold break-all">{{ $unit->serial_number }}</h1>
            <p class="mt-0.5 text-sm">{{ $unit->displayName() }}@if ($unit->product) · <span class="font-mono text-ink-soft">SKU {{ $unit->product->sku }}</span>@endif</p>
            <div class="mt-1.5 flex flex-wrap gap-1.5">
                <x-crm.badge :tone="$unit->status->tone()">{{ $unit->status->label() }}</x-crm.badge>
                @if ($unit->awaitsTestDecision())<x-crm.badge tone="bad">{{ __('service_ui.equipment.flags.test_failed') }}</x-crm.badge>@endif
                @if ($unit->tested_at)<x-crm.badge tone="ok">{{ __('service_ui.equipment.flags.tested', ['date' => $unit->tested_at->format('d.m')]) }}</x-crm.badge>@endif
                @if ($unit->hasSerialConflict())<x-crm.badge tone="bad">{{ __('service_ui.equipment.flags.conflict') }}</x-crm.badge>@endif
                @if ($unit->hasManualOneCTask())<x-crm.badge tone="warn">{{ __('service_ui.equipment.flags.manual_1c') }}</x-crm.badge>@endif
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($openTicket)
                <a href="{{ route('crm.service-tickets.show', $openTicket) }}" class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg" data-open-ticket>{{ __('service_ui.equipment.open_ticket', ['number' => $openTicket->number]) }}</a>
            @elseif ($user->can('create', \App\Models\ServiceTicket::class) && ! $unit->trashed() && $unit->status !== \App\Enums\EquipmentStatus::WrittenOff && ! $unit->awaitsTestDecision())
                <a href="{{ route('crm.service-tickets.create', ['equipment' => $unit->id]) }}" class="inline-flex min-h-11 items-center gap-1 rounded-[9px] bg-primary px-3 text-[13px] font-semibold text-white hover:bg-primary-dark" data-action="new-ticket"><x-crm.icon name="plus" :size="14" /> {{ __('service_ui.equipment.new_ticket') }}</a>
            @endif
            @if ($manage && in_array($unit->status, [\App\Enums\EquipmentStatus::Sold, \App\Enums\EquipmentStatus::ClientOwned], true) && $unit->product_id && ! $openTicket)
                <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg" data-action="return-stock"
                        x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service_ui.equipment.return.title')) }}, body: {{ $J(__('service_ui.equipment.return.body')) }}, confirm: {{ $J(__('service_ui.equipment.return.confirm')) }}, reason: 'required', reasonLabel: {{ $J(__('service_ui.equipment.reason')) }}, note: {{ $J(__('service_ui.equipment.return.note')) }}, action: (input) => $wire.returnToStock(input.reason) })">{{ __('service_ui.equipment.return.button') }}</button>
            @endif
            @if ($unit->hasManualOneCTask() && \Illuminate\Support\Facades\Gate::allows('admin-only'))
                <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg" data-action="manual-done"
                        x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service_ui.equipment.manual.title')) }}, body: {{ $J($unit->manual_1c_reminder->label()) }}, confirm: {{ $J(__('service_ui.equipment.manual.confirm')) }}, action: () => $wire.manualDone() })">{{ __('service_ui.equipment.manual.confirm') }}</button>
            @endif
        </div>
    </div>

    @if ($notice)<div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ $notice }}</div>@endif
    @if ($unit->hasManualOneCTask())<div class="mb-4 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-manual-task>{{ $unit->manual_1c_reminder->label() }}</div>@endif

    {{-- R12: failed pre-sale test, decision needed --}}
    @if ($unit->awaitsTestDecision() || ($unit->test_decision === \App\Enums\EquipmentTestDecision::Repair && $repairTicket))
        <section class="mb-4 rounded-[14px] border border-red-200 bg-bad-bg p-4 text-sm text-bad-fg" data-decision>
            <h2 class="text-[15px] font-bold">{{ $repairTicket ? __('service_ui.equipment.decide.title_repair') : __('service_ui.equipment.decide.title') }}</h2>
            @if ($repairTicket)
                <p class="mt-1">{{ __('service_ui.equipment.decide.in_repair') }} <a href="{{ route('crm.service-tickets.show', $repairTicket) }}" class="font-mono font-semibold underline">{{ $repairTicket->number }}</a></p>
            @else
                @php($test = $unit->serviceTickets->firstWhere('type', \App\Enums\ServiceTicketType::PreSale))
                @if ($test)<p class="mt-1">{{ $test->number }} · {{ $test->diagnosis }}</p>@endif
                <p class="mt-1">{{ __('service_ui.equipment.decide.held') }}</p>
                @if ($manage)
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold text-ink hover:bg-muted-bg" data-action="decide-repair"
                                x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service_ui.equipment.decide.repair_title')) }}, body: {{ $J(__('service_ui.equipment.decide.repair_body')) }}, confirm: {{ $J(__('service.equipment.decisions.repair')) }}, reason: 'optional', reasonLabel: {{ $J(__('service_ui.equipment.decide.repair_fault')) }}, action: (input) => $wire.decide('repair', input.reason) })">{{ __('service.equipment.decisions.repair') }}</button>
                        <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-red-200 bg-white px-3 font-semibold text-red-600 hover:bg-bad-bg" data-action="decide-write-off"
                                x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service.equipment.decisions.write_off')) }}, body: {{ $J(__('service_ui.equipment.decide.write_off_body')) }}, confirm: {{ $J(__('service.equipment.decisions.write_off')) }}, tone: 'danger', reason: 'required', reasonLabel: {{ $J(__('service_ui.equipment.reason')) }}, action: (input) => $wire.decide('write_off', input.reason) })">{{ __('service.equipment.decisions.write_off') }}…</button>
                        <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold text-ink hover:bg-muted-bg" data-action="decide-return"
                                x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service.equipment.decisions.return_to_supplier')) }}, body: {{ $J(__('service_ui.equipment.decide.return_body')) }}, confirm: {{ $J(__('service_ui.equipment.decide.return_confirm')) }}, reason: 'required', reasonLabel: {{ $J(__('service_ui.equipment.decide.note')) }}, action: (input) => $wire.decide('return_to_supplier', input.reason) })">{{ __('service.equipment.decisions.return_to_supplier') }}…</button>
                    </div>
                @endif
            @endif
        </section>
    @endif

    {{-- Serial conflict --}}
    @if ($unit->hasSerialConflict())
        @php($conflictDelivery = $unit->serialConflictDeliveryItem?->delivery)
        <section class="mb-4 rounded-[14px] border border-red-200 bg-bad-bg p-4 text-sm text-bad-fg" data-conflict>
            <h2 class="text-[15px] font-bold">{{ __('service_ui.equipment.flags.conflict') }} · {{ $unit->serial_conflict_kind->label() }}</h2>
            <p class="mt-1">{{ __('service_ui.equipment.conflict.body', ['date' => $unit->serial_conflict_at?->format('d.m.Y'), 'delivery' => $conflictDelivery?->number ?? '—', 'client' => $conflictDelivery?->company?->displayName() ?? '—', 'owner' => $unit->company?->displayName() ?? __('service_ui.list.stock')]) }}</p>
            @if ($manage)
                <div class="mt-3 flex flex-wrap gap-2">
                    <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold text-ink hover:bg-muted-bg" data-action="conflict-keep"
                            x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service_ui.equipment.conflict.keep')) }}, confirm: {{ $J(__('service_ui.equipment.conflict.keep')) }}, reason: 'optional', reasonLabel: {{ $J(__('service_ui.equipment.reason')) }}, action: (input) => $wire.resolveConflict('keep', input.reason) })">{{ __('service_ui.equipment.conflict.keep') }}…</button>
                    <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold text-ink hover:bg-muted-bg" data-action="conflict-move"
                            x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service_ui.equipment.conflict.move')) }}, confirm: {{ $J(__('service_ui.equipment.conflict.move')) }}, reason: 'required', reasonLabel: {{ $J(__('service_ui.equipment.reason')) }}, action: (input) => $wire.resolveConflict('move_owner', input.reason) })">{{ __('service_ui.equipment.conflict.move') }}…</button>
                    <button type="button" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 font-semibold text-ink hover:bg-muted-bg" data-action="conflict-serial"
                            x-data x-on:click="$store.confirm.ask({ title: {{ $J(__('service_ui.equipment.conflict.correct')) }}, confirm: {{ $J(__('service_ui.equipment.conflict.correct')) }}, inputs: [{ name: 'serial', label: {{ $J(__('service_ui.equipment.conflict.new_serial')) }}, value: {{ $J($unit->serial_number) }}, required: true }], reason: 'required', reasonLabel: {{ $J(__('service_ui.equipment.reason')) }}, action: (input) => $wire.resolveConflict('correct_serial', input.reason, input.inputs) })">{{ __('service_ui.equipment.conflict.correct') }}…</button>
                </div>
            @endif
        </section>
    @endif

    @error('form')<div class="mb-4 rounded-[11px] border border-red-200 bg-bad-bg px-4 py-3 text-sm text-bad-fg" role="alert">{{ $message }}</div>@enderror

    <div class="grid gap-4 lg:grid-cols-2">
        {{-- Owner and warranty --}}
        <section class="rounded-[14px] border border-line bg-white" data-card="owner">
            <div class="flex items-center justify-between border-b border-line px-4 py-3 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('service_ui.equipment.owner_card') }}</h2>
                @if ($manage && $editing !== 'owner')<button type="button" wire:click="edit('owner')" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-8" data-action="edit-owner">{{ __('service_ui.equipment.edit') }}</button>@endif
            </div>
            @if ($editing === 'owner')
                <form wire:submit="save" class="grid gap-3 px-4 py-4 sm:px-4.5" data-edit="owner">
                    <div>
                        <span class="{{ $label }}">{{ __('service_ui.equipment.owner') }}</span>
                        <p class="mb-1 text-[13px]">{{ $form['company_id'] ? \App\Models\Company::withTrashed()->find($form['company_id'])?->displayName() : __('service_ui.list.stock') }}
                            @if ($form['company_id'])<button type="button" wire:click="setOwner(null)" class="ml-1 font-semibold text-primary">{{ __('service_ui.equipment.clear') }}</button>@endif</p>
                        <input type="search" wire:model.live.debounce.300ms="ownerSearch" class="{{ $input }}" placeholder="{{ __('service_ui.create.company_placeholder') }}" aria-label="{{ __('service_ui.equipment.owner') }}">
                        @foreach ($this->ownerResults as $company)<button type="button" wire:key="owner-{{ $company->id }}" wire:click="setOwner({{ $company->id }})" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-left text-[13px] hover:bg-muted-bg">{{ $company->displayName() }} <span class="font-mono text-ink-soft">{{ $company->tax_id }}</span></button>@endforeach
                        @error('form.company_id')<p class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <div><label for="eq-sold" class="{{ $label }}">{{ __('service_ui.create.sold_at') }}</label><input id="eq-sold" type="date" wire:model="form.sold_at" class="{{ $input }}"></div>
                        <div><label for="eq-warranty" class="{{ $label }}">{{ __('service_ui.create.warranty_until') }}</label><input id="eq-warranty" type="date" wire:model="form.warranty_until" class="{{ $input }}"></div>
                        <div><label for="eq-supplier" class="{{ $label }}">{{ __('service_ui.equipment.supplier_warranty') }}</label><input id="eq-supplier" type="date" wire:model="form.supplier_warranty_until" class="{{ $input }}"></div>
                    </div>
                    <div><label for="eq-source" class="{{ $label }}">{{ __('service_ui.create.source') }}</label><input id="eq-source" type="text" wire:model="form.warranty_source_note" class="{{ $input }}"></div>
                    <div><label for="eq-reason" class="{{ $label }}">{{ __('service_ui.equipment.reason') }} <span aria-hidden="true">*</span></label><textarea id="eq-reason" wire:model="reason" rows="2" class="w-full rounded-lg border border-line px-3 py-2 text-base sm:text-[13px]" @error('form.reason') aria-invalid="true" @enderror></textarea>
                        <p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.equipment.reason_hint') }}</p>
                        @error('form.reason')<p class="mt-1 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror</div>
                    <div class="flex justify-end gap-2"><button type="button" wire:click="cancelEdit" class="min-h-11 rounded-[9px] border border-line px-4 font-semibold sm:min-h-9">{{ __('crm.confirm.cancel') }}</button><button type="submit" class="min-h-11 rounded-[9px] bg-primary px-4 font-semibold text-white sm:min-h-9" data-action="save-owner">{{ __('service_ui.save.button') }}</button></div>
                </form>
            @else
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                    <dt class="text-ink-soft">{{ __('service_ui.equipment.owner') }}</dt><dd>@if ($unit->company && $user->can('view', $unit->company))<a href="{{ route('crm.clients.show', $unit->company) }}" class="text-primary hover:underline">{{ $unit->company->displayName() }}</a>@else{{ $unit->company?->displayName() ?? __('service_ui.list.stock') }}@endif</dd>
                    <dt class="text-ink-soft">{{ __('service_ui.create.sold_at') }}</dt><dd>{{ $unit->sold_at?->format('d.m.Y') ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('service_ui.create.warranty_until') }}</dt><dd>{{ $unit->company_id === null && $unit->warranty_until === null ? '—' : \App\Services\ServiceTickets\TicketView::warrantyResult($unit->warranty_until)[0] }}@if ($unit->warranty_source_note)<span class="block text-[12.5px] text-ink-soft">{{ $unit->warranty_source_note }}</span>@endif</dd>
                    <dt class="text-ink-soft">{{ __('service_ui.equipment.supplier_warranty') }}</dt><dd>{{ $unit->supplier_warranty_until?->format('d.m.Y') ?? '—' }}</dd>
                </dl>
            @endif
        </section>

        {{-- The unit --}}
        <section class="rounded-[14px] border border-line bg-white" data-card="unit">
            <div class="flex items-center justify-between border-b border-line px-4 py-3 sm:px-4.5">
                <h2 class="text-[15px] font-bold">{{ __('service_ui.equipment.unit_card') }}</h2>
                @if ($manage && $editing !== 'unit')<button type="button" wire:click="edit('unit')" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-8" data-action="edit-unit">{{ __('service_ui.equipment.edit') }}</button>@endif
            </div>
            @if ($editing === 'unit')
                <form wire:submit="save" class="grid gap-3 px-4 py-4 sm:px-4.5" data-edit="unit">
                    <div><label for="eq-serial" class="{{ $label }}">{{ __('service_ui.create.serial') }}</label><input id="eq-serial" type="text" wire:model="form.serial_number" maxlength="64" class="{{ $input }} font-mono" @error('form.serial_number') aria-invalid="true" @enderror>
                        @error('form.serial_number')<p class="mt-1 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror</div>
                    <div><span class="{{ $label }}">{{ __('service_ui.create.product') }}</span>
                        <p class="mb-1 text-[13px]">{{ $form['product_id'] ? \App\Models\Product::withTrashed()->find($form['product_id'])?->name : '—' }}</p>
                        <input type="search" wire:model.live.debounce.300ms="productSearch" class="{{ $input }}" placeholder="{{ __('service_ui.create.product_placeholder') }}" aria-label="{{ __('service_ui.create.product') }}">
                        @foreach ($this->productResults as $product)<button type="button" wire:key="eq-product-{{ $product->id }}" wire:click="setProduct({{ $product->id }})" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-left text-[13px] hover:bg-muted-bg">{{ $product->name }}</button>@endforeach</div>
                    <div><label for="eq-model" class="{{ $label }}">{{ __('service_ui.create.model_text') }}</label><input id="eq-model" type="text" wire:model="form.model_text" class="{{ $input }}"></div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div><label for="eq-condition" class="{{ $label }}">{{ __('service_ui.equipment.condition') }}</label><select id="eq-condition" wire:model="form.condition" class="{{ $input }}">@foreach ($conditions as $condition)<option value="{{ $condition->value }}">{{ $condition->label() }}</option>@endforeach</select></div>
                        <div><label for="eq-counter" class="{{ $label }}">{{ __('service_ui.equipment.counter') }}</label><input id="eq-counter" type="text" inputmode="numeric" wire:model="form.counter_reading" class="{{ $input }}"></div>
                    </div>
                    <div><label for="eq-notes" class="{{ $label }}">{{ __('service_ui.create.notes') }}</label><textarea id="eq-notes" wire:model="form.notes" rows="2" class="w-full rounded-lg border border-line px-3 py-2 text-base sm:text-[13px]"></textarea></div>
                    <div><label for="eq-reason2" class="{{ $label }}">{{ __('service_ui.equipment.reason') }} <span aria-hidden="true">*</span></label><input id="eq-reason2" type="text" wire:model="reason" class="{{ $input }}"><p class="mt-1 text-[12.5px] text-ink-soft">{{ __('service_ui.equipment.reason_product') }}</p>
                        @error('form.reason')<p class="mt-1 text-[12.5px] text-bad-fg" role="alert">{{ $message }}</p>@enderror</div>
                    <div class="flex justify-end gap-2"><button type="button" wire:click="cancelEdit" class="min-h-11 rounded-[9px] border border-line px-4 font-semibold sm:min-h-9">{{ __('crm.confirm.cancel') }}</button><button type="submit" class="min-h-11 rounded-[9px] bg-primary px-4 font-semibold text-white sm:min-h-9" data-action="save-unit">{{ __('service_ui.save.button') }}</button></div>
                </form>
            @else
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                    <dt class="text-ink-soft">{{ __('service_ui.create.product') }}</dt><dd>{{ $unit->displayName() }}</dd>
                    <dt class="text-ink-soft">{{ __('service_ui.equipment.condition') }}</dt><dd>{{ $unit->condition->label() }}</dd>
                    <dt class="text-ink-soft">{{ __('service_ui.equipment.counter') }}</dt><dd>{{ $unit->counter_reading ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('service_ui.create.notes') }}</dt><dd class="break-words whitespace-pre-line">{{ $unit->notes ?: '—' }}</dd>
                </dl>
            @endif
        </section>

        {{-- Service history --}}
        <section class="rounded-[14px] border border-line bg-white" data-card="tickets">
            <h2 class="border-b border-line px-4 py-3 text-[15px] font-bold sm:px-4.5">{{ __('service_ui.equipment.service_history') }}</h2>
            @if ($unit->serviceTickets->isEmpty())
                <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5">{{ __('service_ui.equipment.no_tickets') }}</p>
            @else
                <ul class="divide-y divide-line text-sm sm:text-[13px]">
                    @foreach ($unit->serviceTickets as $ticket)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 sm:px-4.5" wire:key="unit-ticket-{{ $ticket->id }}">
                            <span>@if ($ticket->isVisibleTo($user))<a href="{{ route('crm.service-tickets.show', $ticket) }}" class="font-mono font-semibold text-primary hover:underline">{{ $ticket->number }}</a>@else<span class="font-mono">{{ $ticket->number }}</span>@endif
                                <span class="block text-[12px] text-ink-soft">{{ $ticket->created_at->format('d.m.Y') }} · {{ $ticket->type->label() }}@if ($ticket->company) · {{ $ticket->company->displayName() }}@endif</span></span>
                            @php($resolutionTone = match ($ticket->resolution) {
                                \App\Enums\ServiceResolution::NotRepairable => 'bad',
                                \App\Enums\ServiceResolution::DeclinedByClient => 'muted',
                                \App\Enums\ServiceResolution::Repaired, \App\Enums\ServiceResolution::Replaced => 'ok',
                                default => $ticket->status->tone(),
                            })
                            <span class="flex flex-wrap gap-1"><x-crm.badge :tone="$resolutionTone" data-resolution-tone="{{ $resolutionTone }}">{{ $ticket->resolution?->label($ticket->type) ?? \App\Services\ServiceTickets\TicketView::statusLabel($ticket) }}</x-crm.badge><x-crm.billing-tag :billing="$ticket->billing" /></span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        {{-- Origin --}}
        <section class="rounded-[14px] border border-line bg-white" data-card="origin">
            <h2 class="border-b border-line px-4 py-3 text-[15px] font-bold sm:px-4.5">{{ __('service_ui.equipment.origin') }}</h2>
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 px-4 py-4 text-sm sm:px-4.5 sm:text-[13px]">
                <dt class="text-ink-soft">{{ __('service_ui.equipment.origin') }}</dt><dd>{{ $unit->origin?->label() ?? __('service.equipment.origins.manual') }}</dd>
                @if ($receipt = $unit->goodsReceiptItem?->goodsReceipt)
                    <dt class="text-ink-soft">{{ __('service.equipment.origins.receipt') }}</dt><dd>@if ($user->can('view', $receipt))<a href="{{ route('crm.goods-receipts.show', $receipt) }}" class="font-mono text-primary hover:underline">{{ $receipt->number }}</a>@else<span class="font-mono">{{ $receipt->number }}</span>@endif</dd>
                @endif
                @if ($delivery = $unit->deliveryItem?->delivery)
                    <dt class="text-ink-soft">{{ __('service.equipment.origins.delivery') }}</dt><dd>@if ($user->can('view', $delivery))<a href="{{ route('crm.deliveries.show', $delivery) }}" class="font-mono text-primary hover:underline">{{ $delivery->number }}</a>@else<span class="font-mono">{{ $delivery->number }}</span>@endif
                        <span class="block text-[12px] text-ink-soft">{{ $delivery->delivered_at?->format('d.m.Y') }}</span></dd>
                @endif
                @if ($unit->stock_returns > 0)
                    <dt class="text-ink-soft">{{ __('service_ui.equipment.returns') }}</dt><dd>{{ $unit->stock_returns }} · {{ $unit->returned_to_stock_at?->format('d.m.Y') }}</dd>
                @endif
            </dl>
        </section>
    </div>

    <section class="mt-4 rounded-[14px] border border-line bg-white" data-card="history">
        <h2 class="border-b border-line px-4 py-3 text-[15px] font-bold sm:px-4.5">{{ __('crm.documents.history') }}</h2>
        @if ($unit->statusHistory->isEmpty())
            <p class="px-4 py-4 text-sm text-ink-soft sm:px-4.5" data-history-empty>{{ __('service_ui.equipment.no_history') }}</p>
        @else
            <x-crm.status-timeline :history="$unit->statusHistory" :statuses="\App\Enums\EquipmentStatus::class" />
        @endif
    </section>
</div>
