{{--
    Price agreement page (S8 spec §9, screen 6). Left: lines (product, the client's price-type price, agreed price,
    difference; >20% below gets an amber bar + a warn badge, never blocks). Panel: commands by state, Details (dates and
    note editable in a draft), Checks (overlap preview, flagged lines), History. The bar shows the validity.
--}}
@php($company = $agreement->company)
@php($flaggedRows = $rows->where('flagged', true))
@php($overlaps = $this->overlaps)
@php($replace = $overlaps['replace'][0] ?? null)
@php($conflict = $overlaps['conflicts'][0] ?? null)
@php($input = 'mt-1 block min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary aria-[invalid=true]:border-red-400 sm:min-h-9 sm:text-[13px]')
@php($fmt = fn ($n) => number_format((float) $n, 0, ',', ' '))
@php($pctText = fn (?float $pct) => $pct === null ? '—' : ($pct < 0 ? '−'.number_format(abs($pct), 1, ',', ' ').'%' : '+'.number_format($pct, 1, ',', ' ').'%'))
@php($activateSummary = [
    [__('agreements.fields.client'), $company?->displayName() ?? '—'],
    [__('agreements.fields.valid'), ($agreement->valid_from->lt(today()) ? today() : $agreement->valid_from)->translatedFormat('j M Y').' – '.$agreement->valid_to->translatedFormat('j M Y')],
    [__('agreements.columns.lines'), (string) count($this->lines)],
    [__('agreements.columns.below'), (string) $flaggedRows->count()],
    [__('agreements.reprice.documents'), __('agreements.reprice.counts', $repricing)],
    [__('agreements.fields.created_by'), $agreement->creator?->name ?? '—'],
])
<div x-data x-on:agreement-focus-line.window="$nextTick(() => document.getElementById('line-price-' + $event.detail.key)?.focus())"
     @if ($editable) x-on:keydown.window.prevent.ctrl.s="$wire.save()" x-on:keydown.window.prevent.meta.s="$wire.save()" @endif>
    @if ($editable)
        <x-crm.unsaved-guard :dirty="$dirty" track-input :title="__('companies.guard.title')" :body="__('companies.guard.body')"
                             :confirm="__('crm.offer_editor.discard_new_confirm')" :cancel="__('crm.offer_editor.keep_editing')" />
    @endif

    <nav class="mb-3 text-[13px] text-ink-soft" aria-label="Breadcrumb">
        <a href="{{ route('crm.price-agreements') }}" class="inline-flex min-h-11 items-center hover:underline sm:min-h-0">{{ __('crm.nav.price-agreements') }}</a>
        <span aria-hidden="true">/</span>
        <span class="font-mono">{{ $agreement->number }}</span>
    </nav>

    @if (session('status'))
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status">{{ session('status') }}</div>
    @endif
    <p class="sr-only" role="status" data-status-message>{{ $statusMessage }}</p>
    @if ($statusMessage)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" aria-hidden="true">{{ $statusMessage }}</div>
    @endif

    <x-crm.document-page storage-key="crm-agreement-panel-open" :open-for-errors="$errors->hasAny(['validFrom', 'validTo'])">
        <x-slot:title><span class="font-mono">{{ $agreement->number }}</span></x-slot:title>
        <x-slot:badges>@include('livewire.crm.price-agreements.partials.state-badges', ['agreement' => $agreement])</x-slot:badges>
        <x-slot:total><span class="text-[13px] font-semibold">{{ $agreement->valid_from->translatedFormat('j M Y') }} – {{ $agreement->valid_to->translatedFormat('j M Y') }}</span></x-slot:total>

        <x-slot:actions>
            @if ($editable)
                <x-crm.panel-action variant="primary" icon="send" :label="__('agreements.actions.submit')" data-action="submit"
                                    x-on:click="$wire.submit().then((error) => { if (error) { Alpine.$data(document.querySelector('.doc-page')).openPanel(false); } })" />
            @endif
            @if ($can['reopen'])
                <x-crm.panel-action icon="edit" :label="__('agreements.actions.reopen')" wire-action="reopen" data-action="reopen"
                                    :confirm-title="__('agreements.confirm.reopen_title')" :confirm-body="__('agreements.confirm.reopen_body')" :confirm-label="__('agreements.actions.reopen')" />
            @endif
            @if ($can['decide'])
                @if ($can['activate'])
                    @if ($conflict)
                        <x-crm.panel-action variant="primary" icon="check" :label="__('agreements.actions.activate')" data-action="activate"
                                            x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('agreements.confirm.overlap_title')) }}, body: {{ \Illuminate\Support\Js::from(__('agreements.errors.overlap', ['number' => $conflict->number, 'from' => $conflict->valid_from->translatedFormat('j M Y'), 'to' => $conflict->valid_to->translatedFormat('j M Y')])) }}, confirm: {{ \Illuminate\Support\Js::from(__('agreements.actions.return')) }}, tone: 'primary', reason: 'required', reasonLabel: {{ \Illuminate\Support\Js::from(__('agreements.confirm.comment')) }}, reasonValue: {{ \Illuminate\Support\Js::from(__('agreements.confirm.change_end_date')) }}, action: (input) => $wire.returnToDraft(input.reason) })" />
                    @else
                        <x-crm.panel-action variant="primary" icon="check" :label="$replace ? __('agreements.actions.end_and_activate', ['number' => $replace->number]) : __('agreements.actions.activate')" data-action="activate"
                                            x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('agreements.confirm.activate_title', ['number' => $agreement->number])) }},
                                                body: {{ \Illuminate\Support\Js::from(collect([$replace ? __('agreements.confirm.replaces', ['number' => $replace->number, 'to' => $replace->valid_to->translatedFormat('j M Y'), 'end' => $overlaps['from']->copy()->subDay()->translatedFormat('j M Y')]) : null, $can['selfActivate'] ? __('agreements.confirm.self_activated') : null])->filter()->implode(' ') ?: __('agreements.confirm.activate_body')) }},
                                                summary: {{ \Illuminate\Support\Js::from($activateSummary) }},
                                                warningTitle: {{ \Illuminate\Support\Js::from($flaggedRows->isNotEmpty() ? __('agreements.confirm.flagged_title') : null) }},
                                                warnings: {{ \Illuminate\Support\Js::from($flaggedRows->map(fn ($r) => $r['name'].': '.$pctText($r['pct']))->values()) }},
                                                confirm: {{ \Illuminate\Support\Js::from($replace ? __('agreements.actions.end_and_activate', ['number' => $replace->number]) : __('agreements.actions.activate')) }}, tone: 'primary',
                                                action: () => $wire.activate({{ $replace ? 'true' : 'false' }}) })" />
                    @endif
                @else
                    <x-crm.panel-action variant="primary" icon="check" :label="__('agreements.actions.activate')" disabled data-action="activate" :hint="__('agreements.errors.creator_cannot_activate')" />
                @endif
                <x-crm.panel-action icon="restore" :label="__('agreements.actions.return')" wire-action="returnToDraft" data-action="return"
                                    :confirm-title="__('agreements.confirm.return_title')" :confirm-body="__('agreements.confirm.return_body')" :confirm-label="__('agreements.actions.return')"
                                    confirm-reason="required" :confirm-reason-label="__('agreements.confirm.comment')" />
            @endif
            @if ($can['copy'])
                <x-crm.panel-action icon="copy" :label="__('agreements.actions.copy')" wire-action="copyToDraft" data-action="copy"
                                    :confirm-title="__('agreements.confirm.copy_title')" :confirm-body="__('agreements.confirm.copy_body')" :confirm-label="__('agreements.actions.copy')" />
            @endif
            @if ($can['cancel'])
                <x-crm.panel-action variant="danger" icon="close" :label="__('agreements.actions.cancel')" wire-action="cancelAgreement" data-action="cancel"
                                    :confirm-title="__('agreements.confirm.cancel_title', ['number' => $agreement->number])" :confirm-body="__('agreements.confirm.cancel_body', ['type' => $priceTypeName, 'offers' => $repricing['offers'], 'orders' => $repricing['orders']])"
                                    :confirm-label="__('agreements.actions.cancel')" confirm-reason="required" :confirm-reason-label="__('companies.status.reason')" />
            @endif
            @if ($can['delete'])
                <x-crm.panel-action variant="danger" icon="trash" :label="__('agreements.actions.delete')" wire-action="deleteDraft" data-action="delete"
                                    :confirm-title="__('agreements.confirm.delete_title', ['number' => $agreement->number])" :confirm-body="__('agreements.confirm.delete_body')" :confirm-label="__('agreements.actions.delete')" />
            @endif
        </x-slot:actions>

        <x-slot:sections>
            <x-crm.panel-section name="agreement-details" :title="__('agreements.sections.details')" :force-open="$errors->hasAny(['validFrom', 'validTo'])">
                <dl class="grid grid-cols-[minmax(0,42%)_1fr] gap-x-3 gap-y-2 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]">
                    <dt class="text-ink-soft">{{ __('agreements.fields.client') }}</dt>
                    <dd>@if ($company)<a href="{{ route('crm.clients.show', ['company' => $company, 'tab' => 'agreements']) }}" class="font-semibold text-primary hover:underline">{{ $company->displayName() }}</a>@else — @endif</dd>
                    <dt class="text-ink-soft">{{ __('companies.fields.price_type') }}</dt><dd>{{ $priceTypeName }}</dd>
                    <dt class="text-ink-soft">{{ __('companies.fields.manager') }}</dt><dd>{{ $agreement->manager?->name ?? '—' }}</dd>
                    <dt class="text-ink-soft">{{ __('agreements.fields.created_by') }}</dt><dd>{{ $agreement->creator?->name ?? '—' }}</dd>
                    @if ($agreement->approver)<dt class="text-ink-soft">{{ __('agreements.fields.activated_by') }}</dt><dd>{{ $agreement->approver->name }} · {{ $agreement->approved_at?->translatedFormat('j M Y') }}</dd>@endif
                    @if ($agreement->copiedFrom)<dt class="text-ink-soft">{{ __('agreements.fields.copied_from') }}</dt><dd><a href="{{ route('crm.price-agreements.show', $agreement->copiedFrom) }}" class="font-mono text-primary hover:underline">{{ $agreement->copiedFrom->number }}</a></dd>@endif
                </dl>
                @if ($editable)
                    <div class="flex flex-col gap-3 px-4 pb-4 sm:px-4.5">
                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label for="pa-from" class="block text-sm font-semibold sm:text-[13px]">{{ __('agreements.fields.valid_from') }}</label>
                                <input id="pa-from" type="date" wire:model.live.blur="validFrom" class="{{ $input }}" @error('validFrom') aria-invalid="true" aria-describedby="pa-from-e" @enderror>
                                @error('validFrom')<p id="pa-from-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="pa-to" class="block text-sm font-semibold sm:text-[13px]">{{ __('agreements.fields.valid_to') }}<span class="text-bad-fg">*</span></label>
                                <input id="pa-to" type="date" wire:model.live.blur="validTo" class="{{ $input }}" @error('validTo') aria-invalid="true" aria-describedby="pa-to-e" @enderror>
                                @error('validTo')<p id="pa-to-e" class="mt-1 text-[12.5px] text-bad-fg">{{ $message }}</p>@enderror
                            </div>
                        </div>
                        <p class="text-[12.5px] text-ink-soft">{{ __('agreements.fields.dates_hint') }}</p>
                        <div>
                            <label for="pa-notes" class="block text-sm font-semibold sm:text-[13px]">{{ __('agreements.fields.notes') }}</label>
                            <textarea id="pa-notes" wire:model.live.blur="notes" rows="3" class="{{ $input }} py-2"></textarea>
                        </div>
                    </div>
                @else
                    <dl class="grid grid-cols-[minmax(0,42%)_1fr] gap-x-3 gap-y-2 px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]">
                        <dt class="text-ink-soft">{{ __('agreements.fields.valid') }}</dt><dd>{{ $agreement->valid_from->translatedFormat('j M Y') }} – {{ $agreement->valid_to->translatedFormat('j M Y') }}</dd>
                        <dt class="text-ink-soft">{{ __('agreements.fields.notes') }}</dt><dd class="break-words whitespace-pre-line">{{ $agreement->notes ?: '—' }}</dd>
                    </dl>
                @endif
            </x-crm.panel-section>

            @if ($agreement->isDraft())
                <x-crm.panel-section name="agreement-checks" :title="__('agreements.sections.checks')">
                    <ul class="flex flex-col gap-2 px-4 py-3 text-sm sm:px-4.5 sm:text-[13px]" data-checks>
                        @if ($replace)
                            <li class="rounded-lg bg-warn-bg px-3 py-2 text-warn-fg" data-check="replace">{{ __('agreements.checks.replace', ['number' => $replace->number, 'to' => $replace->valid_to->translatedFormat('j M Y'), 'end' => $overlaps['from']->copy()->subDay()->translatedFormat('j M Y')]) }}</li>
                        @endif
                        @if ($conflict)
                            <li class="rounded-lg bg-bad-bg px-3 py-2 text-bad-fg" data-check="conflict">{{ __('agreements.errors.overlap', ['number' => $conflict->number, 'from' => $conflict->valid_from->translatedFormat('j M Y'), 'to' => $conflict->valid_to->translatedFormat('j M Y')]) }}</li>
                        @endif
                        <li @class(['rounded-lg px-3 py-2', 'bg-warn-bg text-warn-fg' => $flaggedRows->isNotEmpty(), 'bg-canvas text-ink-soft' => $flaggedRows->isEmpty()]) data-check="flagged">{{ trans_choice('agreements.checks.flagged', $flaggedRows->count(), ['count' => $flaggedRows->count(), 'type' => $priceTypeName]) }}</li>
                    </ul>
                </x-crm.panel-section>
            @endif

            <x-crm.panel-section name="agreement-history" :title="__('agreements.sections.history')">
                <ol class="space-y-3 px-4 py-4 sm:px-4.5" data-agreement-history>
                    @foreach ($agreement->statusHistory as $entry)
                        @php($meta = $entry->meta ?? [])
                        <li wire:key="pah-{{ $entry->id }}" class="text-sm sm:text-[13px]">
                            <div class="flex flex-wrap items-center gap-2">
                                <b>{{ $entry->event?->label() ?? ($entry->from_status === null ? __('agreements.history.created') : __('agreements.states.'.$entry->to_status)) }}</b>
                                @if (! empty($meta['self_activated']))<x-crm.badge tone="warn" data-self-activated>{{ __('agreements.history.self_activated') }}</x-crm.badge>@endif
                                <span class="text-ink-soft">{{ $entry->created_at?->translatedFormat('j M Y, H:i') }}</span>
                            </div>
                            <div class="text-ink-soft">{{ $entry->user?->name ?? __('crm.documents.system') }}</div>
                            @foreach (['copied_from' => 'copied_from', 'copied_to' => 'copied_to', 'replaced_by' => 'replaced_by', 'recipient' => 'recipient'] as $key => $label)
                                @if (! empty($meta[$key]))<div>{{ __('agreements.history.'.$label, ['value' => $meta[$key]]) }}</div>@endif
                            @endforeach
                            @if (! empty($meta['replaced']))<div>{{ __('agreements.history.replaced', ['value' => implode(', ', $meta['replaced'])]) }}</div>@endif
                            @if (! empty($meta['dropped']))<div>{{ __('agreements.history.dropped', ['count' => $meta['dropped']]) }}</div>@endif
                            @if (! empty($meta['skipped']))<div>{{ __('agreements.history.skipped_'.$meta['skipped']) }}</div>@endif
                            @if (filled($entry->comment))<div class="mt-0.5 break-words">{{ $entry->comment }}</div>@endif
                        </li>
                    @endforeach
                </ol>
            </x-crm.panel-section>
        </x-slot:sections>

        {{-- Notices above the lines --}}
        @if ($agreement->status === \App\Enums\PriceAgreementStatus::Expired)
            <div class="rounded-[11px] border border-line bg-white px-4 py-3 text-sm text-ink-soft" data-expired-banner>{{ __('agreements.banners.expired', ['date' => $agreement->valid_to->translatedFormat('j M Y'), 'type' => $priceTypeName]) }}</div>
        @elseif (($days = $agreement->endsInDays()) !== null && ! $agreement->isScheduled())
            <div class="flex flex-wrap items-center gap-2 rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-ending-banner>
                <span class="flex-1">{{ trans_choice('agreements.banners.ending', $days, ['date' => $agreement->valid_to->translatedFormat('j M Y'), 'count' => $days]) }}</span>
            </div>
        @elseif ($agreement->isWaiting())
            <div class="rounded-[11px] border border-amber-200 bg-warn-bg px-4 py-3 text-sm text-warn-fg" data-waiting-banner>{{ __('agreements.banners.waiting', ['name' => $agreement->submitter?->name ?? '—', 'date' => $agreement->submitted_at?->translatedFormat('j M Y, H:i')]) }}</div>
        @endif

        <section class="@container overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="pa-lines-title" data-agreement-lines x-data="{ sheet: null }">
            <div class="flex items-center gap-2 border-b border-line px-4 py-3.5 sm:px-4.5">
                <h2 id="pa-lines-title" class="flex-1 text-[15px] font-bold">{{ __('crm.documents.lines') }} <span class="font-normal text-ink-soft">{{ count($lines) }}</span></h2>
            </div>

            @if ($editable)
                {{-- The offer editor's keyboard combobox (S8 QA D4): ↑/↓ move, Enter adds, Esc clears; stale results can't be clicked. --}}
                @php($searchLong = \App\Services\Search\SearchTerm::isLongEnough($productSearch))
                <div class="border-b border-line px-4 py-3 sm:px-4.5" data-guard-ignore
                     x-data="{
                         active: -1,
                         options() { return [...$root.querySelectorAll('[role=option]')]; },
                         move(step) {
                             const options = this.options();
                             if (! options.length) { return; }
                             this.active = (this.active + step + options.length) % options.length;
                             options[this.active].scrollIntoView({ block: 'nearest' });
                         },
                         async pick(productId) {
                             await $wire.addProduct(productId);
                             this.active = -1;
                         },
                     }">
                    <label for="pa-product-search" class="mb-1 block text-sm font-semibold sm:text-[12.5px]">{{ __('agreements.editor.add_product_label') }}</label>
                    <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft focus-within:border-primary">
                        <x-crm.icon name="search" :size="14" />
                        <input id="pa-product-search" x-ref="productSearch" type="search" autocomplete="off" wire:model.live.debounce.300ms="productSearch"
                               role="combobox" aria-autocomplete="list" aria-controls="pa-product-results" aria-describedby="pa-product-hint"
                               aria-expanded="{{ $searchLong ? 'true' : 'false' }}"
                               x-bind:aria-activedescendant="active >= 0 ? 'pa-product-option-' + active : null"
                               x-on:input="active = -1; document.getElementById('pa-product-results')?.setAttribute('data-stale', '')"
                               x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                               x-on:keydown.enter.prevent="if (active >= 0) { options()[active]?.click(); }"
                               x-on:keydown.escape.prevent="$wire.set('productSearch', ''); active = -1"
                               placeholder="{{ __('agreements.editor.add_product') }}"
                               class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                    </div>
                    <p id="pa-product-hint" @class(['mt-1 text-[12.5px] text-ink-soft', 'sr-only' => $searchLong])>{{ $searchLong ? __('crm.offer_editor.results_label') : __('crm.offer_editor.min_chars') }}</p>
                    @if ($searchLong)
                        <ul id="pa-product-results" role="listbox" aria-label="{{ __('crm.offer_editor.results_label') }}" data-product-results
                            class="mt-2 max-h-80 divide-y divide-line overflow-y-auto rounded-[9px] border border-line transition-opacity data-stale:pointer-events-none data-stale:opacity-40"
                            data-term="{{ $productSearch }}" wire:loading.attr="data-stale" wire:target="productSearch"
                            x-on:click.capture="if ($el.hasAttribute('data-stale') || $el.dataset.term !== $refs.productSearch.value) { $event.preventDefault(); $event.stopImmediatePropagation(); }">
                            @forelse ($this->productResults as $product)
                                <li id="pa-product-option-{{ $loop->index }}" role="option" wire:key="pr-{{ $product->id }}" data-add-product="{{ $product->id }}"
                                    x-bind:aria-selected="(active === {{ $loop->index }}).toString()" aria-selected="false"
                                    x-on:click="pick({{ $product->id }})" x-on:mouseenter="active = {{ $loop->index }}" x-bind:class="active === {{ $loop->index }} && 'bg-muted-bg'"
                                    class="flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-muted-bg sm:text-[13px]">
                                    <span class="min-w-0 flex-1"><span class="block font-semibold break-words">{{ $product->name }}</span><span class="font-mono text-xs text-ink-soft">{{ $product->sku }} · {{ \App\Models\Product::unitLabel($product->unit) }}</span></span>
                                    <span class="text-ink-soft tabular-nums">{{ isset($this->references[$product->id]) ? $fmt($this->references[$product->id]) : '—' }}</span>
                                </li>
                            @empty
                                <li class="px-3 py-3 text-sm text-ink-soft" role="presentation">{{ __('agreements.editor.no_products') }}</li>
                            @endforelse
                        </ul>
                    @endif
                </div>
            @endif

            @if ($flaggedRows->isNotEmpty())
                <p class="border-b border-line bg-warn-bg px-4 py-2 text-[13px] text-warn-fg sm:px-4.5" data-flagged-summary>{{ trans_choice('agreements.editor.flagged_summary', $flaggedRows->count(), ['count' => $flaggedRows->count(), 'type' => $priceTypeName]) }}</p>
            @endif
            @error('lines')<p class="border-b border-line bg-bad-bg px-4 py-2 text-[13px] text-bad-fg sm:px-4.5" role="alert">{{ $message }}</p>@enderror

            @if ($rows->isEmpty())
                <div class="px-4 py-10 text-center sm:px-4.5" data-lines-empty>
                    <x-crm.icon name="price-agreements" :size="28" class="mx-auto text-ink-soft" />
                    <p class="mt-2 font-semibold">{{ __('agreements.editor.no_lines') }}</p>
                    <p class="mt-1 text-sm text-ink-soft">{{ __('agreements.editor.no_lines_hint', ['type' => $priceTypeName]) }}</p>
                </div>
            @else
                {{-- relative: the sr-only header text stays inside the scroll box (S8 QA D3). Phones: product · agreed · difference; a tap opens the line's bottom sheet. --}}
                <div class="relative overflow-x-auto" data-lines-scroll>
                    <table class="w-full border-collapse text-[13px]">
                        <thead>
                            <tr class="text-left text-xs font-semibold tracking-wide text-ink-soft uppercase">
                                <th class="hidden border-b border-line px-3 py-2.5 sm:table-cell sm:px-4.5">№</th>
                                <th class="border-b border-line px-3 py-2.5">{{ __('agreements.columns.product') }}</th>
                                <th class="hidden border-b border-line px-3 py-2.5 text-right sm:table-cell">{{ $priceTypeName }}</th>
                                <th class="border-b border-line px-3 py-2.5 text-right">{{ __('agreements.columns.agreed') }}</th>
                                <th class="border-b border-line px-3 py-2.5 text-right">{{ __('agreements.columns.difference') }}</th>
                                @if ($editable)<th class="hidden border-b border-line px-3 py-2.5 sm:table-cell"><span class="sr-only">{{ __('agreements.editor.remove') }}</span></th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $index => $row)
                                @php($unit = \App\Models\Product::unitLabel($row['unit']))
                                <tr wire:key="line-{{ $row['key'] }}" @class(['border-b border-line last:border-b-0', 'shadow-[inset_4px_0_0_var(--color-amber-400)]' => $row['flagged'], 'bg-primary-light/60' => $highlightKey === $row['key']]) data-line="{{ $index + 1 }}" @if ($row['flagged']) data-flagged @endif>
                                    <td class="hidden px-3 py-2.5 tabular-nums sm:table-cell sm:px-4.5">{{ $index + 1 }}</td>
                                    <td class="px-3 py-2.5">
                                        @if ($editable)
                                            {{-- Phones: the name is a 44px target that opens the line's sheet. --}}
                                            <button type="button" x-on:click="sheet = @js($row['key'])" class="block min-h-11 w-full cursor-pointer text-left sm:pointer-events-none sm:min-h-0"
                                                    aria-label="{{ __('agreements.editor.edit_line', ['line' => $index + 1, 'name' => $row['name']]) }}" data-open-sheet="{{ $index + 1 }}">
                                                <span @class(['block font-semibold break-words', 'text-ink-soft' => $row['unavailable']])>{{ $row['name'] }}</span>
                                                <span class="block font-mono text-xs text-ink-soft">{{ $row['sku'] }} · {{ $unit }}</span>
                                            </button>
                                        @else
                                            <div @class(['font-semibold', 'text-ink-soft' => $row['unavailable']])>{{ $row['name'] }}</div>
                                            <div class="font-mono text-xs text-ink-soft">{{ $row['sku'] }} · {{ $unit }}</div>
                                        @endif
                                        @if ($row['unavailable'])<x-crm.badge tone="muted">{{ __('crm.documents.'.$row['unavailable'].'_product') }}</x-crm.badge>@endif
                                    </td>
                                    <td class="hidden px-3 py-2.5 text-right tabular-nums sm:table-cell">{{ $row['reference'] !== null ? $fmt($row['reference']) : '—' }}</td>
                                    <td class="px-3 py-2.5 text-right">
                                        @if ($editable)
                                            <span class="font-semibold tabular-nums sm:hidden">{{ $row['price'] !== '' && is_numeric($row['price']) ? $fmt($row['price']) : '—' }}</span>
                                            <input id="line-price-{{ $row['key'] }}" type="text" inputmode="numeric" wire:model.live.debounce.500ms="lines.{{ $index }}.price"
                                                   aria-label="{{ __('agreements.editor.price_label', ['line' => $index + 1, 'name' => $row['name']]) }}"
                                                   class="ml-auto hidden min-h-9 w-32 rounded-[9px] border border-line px-2 text-right text-[13px] tabular-nums sm:block" @error('lines.'.$index.'.price') aria-invalid="true" @enderror>
                                            @error('lines.'.$index.'.price')<p class="mt-1 text-[12px] text-bad-fg">{{ $message }}</p>@enderror
                                        @else
                                            <span class="font-semibold tabular-nums">{{ $row['price'] !== '' ? $fmt($row['price']) : '—' }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                        @if ($row['flagged'])
                                            <x-crm.badge tone="warn" aria-label="{{ __('agreements.editor.below_label', ['pct' => number_format(abs($row['pct']), 1, ',', ' ')]) }}">{{ $pctText($row['pct']) }}</x-crm.badge>
                                        @else
                                            <span class="tabular-nums text-ink-soft">{{ $pctText($row['pct']) }}</span>
                                        @endif
                                    </td>
                                    @if ($editable)
                                        <td class="hidden px-2 py-2.5 text-right sm:table-cell"><button type="button" wire:click="removeLine('{{ $row['key'] }}')" class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg text-ink-soft hover:bg-muted-bg" aria-label="{{ __('agreements.editor.remove_line', ['line' => $index + 1]) }}"><x-crm.icon name="trash" :size="15" /></button></td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($editable)
                    {{-- Phone editing (spec §9.1, user 2026-11-06): one bottom sheet per line, 16px input, live difference, Remove apart, Done. --}}
                    @foreach ($rows as $index => $row)
                        <div wire:key="line-sheet-{{ $row['key'] }}" x-show="sheet === @js($row['key'])" x-cloak class="fixed inset-0 z-[60] flex items-end sm:hidden" x-on:keydown.escape.stop="sheet = null" data-line-sheet="{{ $index + 1 }}">
                            <div class="absolute inset-0 bg-ink/45" x-on:click="sheet = null" aria-hidden="true"></div>
                            <div class="relative max-h-[92dvh] w-full overflow-y-auto rounded-t-2xl bg-white px-4 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))]" role="dialog" aria-modal="true"
                                 aria-labelledby="pa-sheet-title-{{ $row['key'] }}" x-trap.inert.noscroll="sheet === @js($row['key'])">
                                <h3 id="pa-sheet-title-{{ $row['key'] }}" class="text-base font-bold">{{ __('agreements.editor.sheet_title', ['line' => $index + 1]) }}</h3>
                                <p class="mt-0.5 text-sm break-words">{{ $row['name'] }} · <span class="font-mono text-ink-soft">{{ $row['sku'] }} · {{ \App\Models\Product::unitLabel($row['unit']) }}</span></p>
                                <dl class="mt-3 grid grid-cols-2 gap-2 text-sm">
                                    <dt class="text-ink-soft">{{ $priceTypeName }}</dt>
                                    <dd class="text-right tabular-nums">{{ $row['reference'] !== null ? $fmt($row['reference']) : '—' }}</dd>
                                    <dt class="text-ink-soft">{{ __('agreements.columns.difference') }}</dt>
                                    <dd @class(['text-right tabular-nums', 'font-semibold text-warn-fg' => $row['flagged']])>{{ $pctText($row['pct']) }}</dd>
                                </dl>
                                <label for="sheet-price-{{ $row['key'] }}" class="mt-3 mb-1 block text-sm font-semibold">{{ __('agreements.columns.agreed') }}</label>
                                <input id="sheet-price-{{ $row['key'] }}" type="text" inputmode="numeric" wire:model.live.debounce.400ms="lines.{{ $index }}.price"
                                       class="min-h-12 w-full rounded-lg border border-line bg-white px-3 text-right text-base tabular-nums outline-none focus:border-primary">
                                @error('lines.'.$index.'.price')<p class="mt-1 text-[12px] text-bad-fg">{{ $message }}</p>@enderror
                                <div class="mt-5 flex items-center justify-between gap-3">
                                    <button type="button" wire:click="removeLine('{{ $row['key'] }}')" x-on:click="sheet = null" class="inline-flex min-h-12 cursor-pointer items-center rounded-lg px-3 font-semibold text-red-600 hover:bg-bad-bg">{{ __('agreements.editor.remove_line', ['line' => $index + 1]) }}</button>
                                    <button type="button" x-on:click="sheet = null" class="inline-flex min-h-12 cursor-pointer items-center rounded-lg bg-primary px-6 font-semibold text-white">{{ __('agreements.editor.done') }}</button>
                                </div>
                            </div>
                        </div>
                    @endforeach
                @endif
            @endif
        </section>

        @if ($editable)
            <div class="sticky bottom-0 z-10 flex justify-end gap-2 rounded-[14px] border border-line bg-white/95 px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_-4px_16px_rgba(15,23,42,.08)]" data-command-bar>
                <button type="button" wire:click="save" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-[15px] font-semibold hover:bg-muted-bg sm:min-h-10 sm:text-[13px]" data-action="save">{{ __('agreements.actions.save') }}</button>
                <button type="button" x-on:click="$wire.submit()" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark sm:min-h-10 sm:text-[13px]" data-action="submit-bar">{{ __('agreements.actions.submit') }}</button>
            </div>
        @endif
    </x-crm.document-page>
</div>
