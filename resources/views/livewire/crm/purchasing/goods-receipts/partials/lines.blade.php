{{--
    The counted lines (S12 spec §3.5 / §3.7). Counting ($editing): accepted and rejected per line (≤ open, D5) and a
    "Details" dialog per line (bottom sheet on phones): reject reason, condition, supplier warranty and, for serialized
    products, the serial scan / paste list with a live count. Serials match by trim + case only (S10 rule; "SN-1" and
    "SN1" are different). Read-only otherwise: tags and the serial list.
--}}
<section class="overflow-hidden rounded-[14px] border border-line bg-white" data-gr-lines>
    <h2 id="gr-lines" tabindex="-1" class="border-b border-line px-4 py-3.5 text-[15px] font-bold outline-none sm:px-4.5">{{ __('crm.documents.lines') }}</h2>
    <ul class="divide-y divide-line">
        @foreach ($lines as $index => $line)
            @php($poItem = $this->poItems[$line['purchase_order_item_id']] ?? null)
            @php($serialized = (bool) $poItem?->product?->is_serialized)
            @php($open = $this->open[$line['purchase_order_item_id']] ?? 0)
            @php($units = is_numeric($line['qty_received']) ? (int) floor((float) $line['qty_received']) : 0)
            @php($item = $items[$line['purchase_order_item_id']] ?? null)
            @php($unitLabel = \App\Models\Product::unitLabel($poItem?->unit))
            @php($lineErrors = collect(['qty_received', 'qty_rejected', 'reason', 'condition', 'warranty', 'serials'])->mapWithKeys(fn ($part) => [$part => $errors->first("lines.{$index}.{$part}")])->filter())
            @php($reasonMissing = $editing && is_numeric($line['qty_rejected']) && (float) $line['qty_rejected'] > 0 && $line['reject_reason_code'] === '')
            @php($dialogError = $lineErrors->only(['reason', 'condition', 'warranty', 'serials'])->isNotEmpty())
            <li wire:key="gr-line-{{ $line['purchase_order_item_id'] }}" @class(['px-4 py-3 sm:px-4.5', 'shadow-[inset_3px_0_0_var(--color-red-500)]' => $lineErrors->isNotEmpty()]) data-line="{{ $poItem?->line_no }}"
                x-on:gr-open-line.window="if ($event.detail === {{ $index }}) { open = true }"
                x-data="{
                    open: false, input: '', paste: '', message: '',
                    serverErrors: {{ \Illuminate\Support\Js::from((object) ($serialErrors[$index] ?? [])) }},
                    list: $wire.$entangle('lines.{{ $index }}.serials'),
                    get units() { return Math.floor(Number($wire.lines[{{ $index }}]?.qty_received) || 0); },
                    norm(value) { return String(value).trim().toLowerCase(); },
                    isDuplicate(index) { const key = this.norm(this.list[index]); return this.list.findIndex((serial) => this.norm(serial) === key) !== index; },
                    add(value) {
                        const serial = String(value).trim();
                        if (serial === '') { return; }
                        if (this.list.some((existing) => this.norm(existing) === this.norm(serial))) { this.message = {{ \Illuminate\Support\Js::from(__('purchasing.gr.serial_duplicate')) }} + ' ' + serial; return; }
                        this.list = [...this.list, serial];
                        this.message = serial + ' ' + {{ \Illuminate\Support\Js::from(__('purchasing.gr.serial_added')) }} + ' · ' + this.list.length + ' / ' + this.units;
                        window.dispatchEvent(new CustomEvent('crm-guard-dirty'));
                    },
                    addPasted() {
                        const skipped = [];
                        let added = 0;
                        this.paste.split(/[\s,;]+/).map((serial) => serial.trim()).filter((serial) => serial !== '').forEach((serial) => {
                            if (this.list.some((existing) => this.norm(existing) === this.norm(serial))) { skipped.push(serial); return; }
                            this.list = [...this.list, serial]; added++;
                        });
                        this.paste = '';
                        this.message = {{ \Illuminate\Support\Js::from(__('purchasing.gr.paste_result')) }}.replace(':added', added).replace(':count', this.list.length + ' / ' + this.units)
                            + (skipped.length ? ' ' + {{ \Illuminate\Support\Js::from(__('purchasing.gr.paste_skipped')) }} + ' ' + skipped.join(', ') : '');
                        window.dispatchEvent(new CustomEvent('crm-guard-dirty'));
                    },
                    remove(index) { this.list = this.list.filter((_, i) => i !== index); window.dispatchEvent(new CustomEvent('crm-guard-dirty')); },
                }">
                <div class="grid gap-2 @container sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
                    <div class="min-w-0">
                        <b class="block break-words">{{ $poItem?->line_no }}. {{ $poItem?->name }}</b>
                        <span class="font-mono text-xs text-ink-soft">{{ $poItem?->sku }}</span>
                        <span class="mt-1 flex flex-wrap gap-1">
                            @if ($line['condition'] !== 'new')<x-crm.badge tone="info">{{ \App\Enums\EquipmentCondition::from($line['condition'])->label() }}</x-crm.badge>@endif
                            @if ($line['supplier_warranty_months'] !== '')<x-crm.badge tone="muted">{{ __('purchasing.gr.warranty_tag', ['months' => $line['supplier_warranty_months']]) }}</x-crm.badge>@endif
                            @if ((float) $line['qty_rejected'] > 0 && $line['reject_reason_code'] !== '')<x-crm.badge tone="warn">{{ \App\Enums\GoodsReceiptRejectReason::from($line['reject_reason_code'])->label() }}</x-crm.badge>@endif
                            @if ($reasonMissing)<x-crm.badge tone="warn" data-reason-missing>{{ __('purchasing.gr.reason_missing') }}</x-crm.badge>@endif
                        </span>
                    </div>
                    @if ($editing)
                        <div class="grid grid-cols-[auto_88px_88px] items-end gap-2 sm:grid-cols-[auto_96px_96px_auto]">
                            <div class="text-right text-[12.5px] text-ink-soft">{{ __('purchasing.fields.open') }}<span class="block text-sm font-semibold text-ink tabular-nums" data-open>{{ $qty($open) }} {{ $unitLabel }}</span></div>
                            <div>
                                <label for="gr-accepted-{{ $index }}" class="block text-[12px] text-ink-soft">{{ __('purchasing.fields.received') }}</label>
                                <input id="gr-accepted-{{ $index }}" type="number" inputmode="decimal" min="0" wire:model.live.debounce.400ms="lines.{{ $index }}.qty_received" class="{{ $inputClass }} text-right tabular-nums"
                                       @if (isset($lineErrors['qty_received']) || (is_numeric($line['qty_received']) && is_numeric($line['qty_rejected']) && (float) $line['qty_received'] + (float) $line['qty_rejected'] > $open)) aria-invalid="true" aria-describedby="gr-over-{{ $index }} gr-line-error-{{ $index }}" @endif>
                            </div>
                            <div>
                                <label for="gr-rejected-{{ $index }}" class="block text-[12px] text-ink-soft">{{ __('purchasing.fields.rejected') }}</label>
                                <input id="gr-rejected-{{ $index }}" type="number" inputmode="decimal" min="0" wire:model.live.debounce.400ms="lines.{{ $index }}.qty_rejected" class="{{ $inputClass }} text-right tabular-nums" @if (isset($lineErrors['qty_rejected'])) aria-invalid="true" aria-describedby="gr-line-error-{{ $index }}" @endif>
                            </div>
                            <button type="button" x-on:click="open = true" @class(['col-span-3 inline-flex min-h-11 cursor-pointer items-center justify-center gap-1.5 rounded-[9px] border px-3 text-[13px] font-semibold sm:col-span-1', 'border-amber-300 bg-warn-bg text-warn-fg' => $reasonMissing || $dialogError, 'border-line bg-white hover:bg-muted-bg' => ! $reasonMissing && ! $dialogError]) data-line-details @if ($dialogError) aria-describedby="gr-line-error-{{ $index }}" @endif>
                                <x-crm.icon name="more" :size="15" />
                                @if ($serialized)
                                    <span x-text="{{ \Illuminate\Support\Js::from(__('purchasing.gr.serials')) }} + ' ' + list.length + ' / ' + units"
                                          x-bind:class="list.length === units ? 'text-ok-fg' : (list.length > units ? 'text-bad-fg' : 'text-warn-fg')"></span>
                                @else
                                    <span>{{ __('purchasing.gr.details') }}</span>
                                @endif
                            </button>
                        </div>
                    @else
                        <dl class="grid grid-cols-2 gap-x-4 text-right text-[13px]">
                            <dt class="text-ink-soft">{{ __('purchasing.fields.received') }}</dt><dd class="font-semibold tabular-nums">{{ $qty($line['qty_received']) }} {{ $unitLabel }}</dd>
                            <dt class="text-ink-soft">{{ __('purchasing.fields.rejected') }}</dt><dd class="tabular-nums">{{ $qty($line['qty_rejected']) }}</dd>
                        </dl>
                    @endif
                </div>
                @if ($editing && is_numeric($line['qty_received']) && is_numeric($line['qty_rejected']) && (float) $line['qty_received'] + (float) $line['qty_rejected'] > $open)
                    <p id="gr-over-{{ $index }}" class="mt-1 text-[12.5px] font-semibold text-bad-fg" data-over-open>{{ __('purchasing.gr.over_open', ['qty' => $qty($open)]) }}</p>
                @endif
                @if ($lineErrors->isNotEmpty())
                    <p id="gr-line-error-{{ $index }}" class="mt-1 text-[12.5px] font-semibold text-bad-fg [overflow-wrap:anywhere]" data-line-error>{{ $lineErrors->first() }}</p>
                @endif
                @if (! $editing && $line['serials'] !== [])
                    <details class="mt-2 text-[13px]"><summary class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary sm:min-h-0">{{ __('purchasing.gr.serials') }} ({{ count($line['serials']) }})</summary>
                        <ul class="mt-1 grid grid-cols-2 gap-1 font-mono text-xs sm:grid-cols-4" data-serial-list>@foreach ($line['serials'] as $serial)<li>{{ $serial }}</li>@endforeach</ul>
                    </details>
                @endif

                @if ($editing)
                    <div x-cloak x-show="open" class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center sm:p-4" x-on:keydown.escape.stop="open = false">
                        <div class="absolute inset-0 bg-ink/45" x-on:click="open = false" aria-hidden="true"></div>
                        <div role="dialog" aria-modal="true" aria-labelledby="gr-line-title-{{ $index }}" x-trap.inert.noscroll="open"
                             class="relative flex max-h-[92dvh] w-full flex-col overflow-y-auto rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-[520px] sm:rounded-2xl">
                            <div class="flex items-start gap-2">
                                <h3 id="gr-line-title-{{ $index }}" tabindex="-1" class="min-w-0 flex-1 pt-1.5 text-[17px] font-bold outline-none">{{ $poItem?->line_no }}. {{ $poItem?->name }}</h3>
                                <button type="button" x-on:click="open = false" class="-mr-2 flex size-11 flex-none cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg" aria-label="{{ __('crm.confirm.close') }}"><x-crm.icon name="close" :size="18" /></button>
                            </div>
                            @if ($dialogError)<p class="mt-2 rounded-[9px] border border-red-200 bg-bad-bg px-3 py-2 text-[13px] text-bad-fg [overflow-wrap:anywhere]" data-dialog-error>{{ $lineErrors->only(['reason', 'condition', 'warranty', 'serials'])->first() }}</p>@endif
                            @if ((float) $line['qty_rejected'] > 0)
                                <fieldset class="mt-3">
                                    <legend class="mb-1 text-[13px] font-semibold">{{ __('purchasing.gr.reject_reason') }}</legend>
                                    <div class="grid gap-1.5 sm:grid-cols-2">
                                        @foreach (\App\Enums\GoodsReceiptRejectReason::cases() as $reasonOption)
                                            <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line px-3 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                                <input type="radio" value="{{ $reasonOption->value }}" wire:model.live="lines.{{ $index }}.reject_reason_code" class="accent-primary"> {{ $reasonOption->label() }}
                                            </label>
                                        @endforeach
                                    </div>
                                    @if ($line['reject_reason_code'] === 'other')
                                        <input type="text" maxlength="1000" wire:model="lines.{{ $index }}.reject_reason_text" aria-label="{{ __('purchasing.gr.reject_reason') }}" class="{{ $inputClass }} mt-2">
                                    @endif
                                </fieldset>
                            @endif
                            <fieldset class="mt-3">
                                <legend class="mb-1 text-[13px] font-semibold">{{ __('purchasing.gr.condition') }}</legend>
                                <div class="grid gap-1.5 sm:grid-cols-3">
                                    @foreach (\App\Enums\EquipmentCondition::cases() as $condition)
                                        <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-[9px] border border-line px-3 has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                            <input type="radio" value="{{ $condition->value }}" wire:model.live="lines.{{ $index }}.condition" class="accent-primary"> {{ $condition->label() }}
                                        </label>
                                    @endforeach
                                </div>
                                @if ($line['condition'] !== 'new')<p class="mt-1 text-[12px] text-ink-soft">{{ __('purchasing.gr.pre_sale_hint') }}</p>@endif
                            </fieldset>
                            <label for="gr-warranty-{{ $index }}" class="mt-3 text-[13px] font-semibold">{{ __('purchasing.gr.supplier_warranty') }}</label>
                            <input id="gr-warranty-{{ $index }}" type="number" inputmode="numeric" min="0" max="120" wire:model="lines.{{ $index }}.supplier_warranty_months" class="{{ $inputClass }} mt-1 max-w-40">

                            @if ($serialized)
                                <div class="mt-4 border-t border-line pt-3" data-serial-entry>
                                    <div class="flex items-center justify-between">
                                        <span class="text-[13px] font-semibold">{{ __('purchasing.gr.serials') }}</span>
                                        <span class="text-[13px] font-semibold tabular-nums" aria-live="polite" x-text="list.length + ' / ' + units"></span>
                                    </div>
                                    <label for="gr-scan-{{ $index }}" class="mt-2 block text-[12.5px] text-ink-soft">{{ __('purchasing.gr.scan') }}</label>
                                    <input id="gr-scan-{{ $index }}" type="text" x-model="input" autocomplete="off" autocapitalize="characters" spellcheck="false"
                                           x-on:keydown.enter.prevent="add(input); input = ''" class="{{ $inputClass }}">
                                    <details class="mt-2 text-[13px]"><summary class="inline-flex min-h-11 cursor-pointer items-center font-semibold text-primary sm:min-h-0">{{ __('purchasing.gr.paste') }}</summary>
                                        <textarea x-model="paste" rows="3" aria-label="{{ __('purchasing.gr.paste') }}" class="{{ $inputClass }} mt-1 py-2"></textarea>
                                        <button type="button" x-on:click="addPasted()" class="mt-1 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line px-3 font-semibold hover:bg-muted-bg">{{ __('purchasing.gr.paste_add') }}</button>
                                    </details>
                                    <p class="mt-1 text-[12.5px] text-ink-soft" aria-live="polite" x-text="message"></p>
                                    <ul class="mt-2 divide-y divide-line rounded-[9px] border border-line" aria-label="{{ __('purchasing.gr.serials') }}">
                                        <template x-for="(serial, i) in list" :key="i">
                                            <li class="flex min-h-11 items-center justify-between gap-2 px-3 font-mono text-[13px]">
                                                <span><span class="text-ink-soft" x-text="(i + 1) + '.'"></span> <span x-text="serial"></span>
                                                    <span class="ml-1 font-sans text-[12px] font-semibold text-bad-fg" x-show="isDuplicate(i)">{{ __('purchasing.gr.serial_duplicate') }}</span>
                                                    <span class="ml-1 font-sans text-[12px] font-semibold text-bad-fg" x-show="i >= units">{{ __('purchasing.gr.serial_extra') }}</span>
                                                    <span class="ml-1 block font-sans text-[12px] font-semibold text-bad-fg" x-show="serverErrors[serial]" x-text="serverErrors[serial]" data-serial-error></span>
                                                </span>
                                                <button type="button" x-on:click="remove(i)" class="flex size-11 cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg" x-bind:aria-label="{{ \Illuminate\Support\Js::from(__('purchasing.gr.remove_serial')) }} + ': ' + serial">
                                                    <x-crm.icon name="close" :size="15" />
                                                </button>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            @endif
                            <div class="sticky bottom-0 -mx-5 mt-4 bg-white px-5 pt-2">
                                <button type="button" x-on:click="open = false" class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark">{{ __('purchasing.gr.done') }}</button>
                            </div>
                        </div>
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
</section>
