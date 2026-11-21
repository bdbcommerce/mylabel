<div x-data x-on:si-row-linked.window="$nextTick(() => (document.querySelector('[data-choose]') ?? document.getElementById('si-unmatched-title'))?.focus())">
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.purchasing') }} / {{ __('crm.nav.supplier-invoices') }}</div>
        <h1 id="si-unmatched-title" tabindex="-1" class="mt-1 text-[22px] font-bold">{{ __('supplier_invoices.ui.tabs.unmatched') }}</h1>
        <p class="mt-1 text-[13px] text-ink-soft">{{ __('supplier_invoices.ui.unmatched.intro') }}</p>
    </div>

    @include('livewire.crm.purchasing.supplier-invoices.partials.tabs', ['current' => 'unmatched'])

    <div aria-live="polite">
        @if ($resultText)
            <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-link-result>
                ✓ {{ $resultText }}
                @if ($result !== [])
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($result as $touched)
                            <li><a href="{{ route('crm.supplier-invoices.show', $touched['id']) }}" class="font-mono font-semibold underline">{{ $touched['number'] }}</a> — {{ $touched['auto'] ? __('supplier_invoices.ui.flags.auto') : $touched['status'] }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </div>

    <div class="mb-3 flex flex-wrap gap-2">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('supplier_invoices.ui.unmatched.search') }}" aria-label="{{ __('supplier_invoices.ui.unmatched.search') }}"
               class="min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base sm:w-72 sm:min-h-9 sm:text-[13px]">
        <select wire:model.live="supplier" aria-label="{{ __('supplier_invoices.ui.header.supplier') }}" class="min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base sm:w-72 sm:min-h-9 sm:text-[13px]">
            <option value="">{{ __('supplier_invoices.ui.dictionary.all_suppliers') }}</option>
            @foreach ($suppliers as $id => $group)
                <option value="{{ $id }}">{{ $group['name'] ?? __('supplier_invoices.ui.list.no_supplier') }} ({{ $group['count'] }})</option>
            @endforeach
        </select>
    </div>

    <div class="overflow-hidden rounded-[14px] border border-line bg-white">
        @if ($total === 0)
            <div class="px-4 py-12 text-center" data-empty>
                <p class="font-semibold">{{ __('supplier_invoices.ui.unmatched.empty') }}</p>
                <p class="mt-1 text-[13px] text-ink-soft">{{ __('supplier_invoices.ui.unmatched.empty_hint') }}</p>
            </div>
        @else
            @foreach ($pageRows as $companyId => $group)
                <div class="border-b border-line bg-canvas px-4 py-2.5 text-[14px] font-bold last:border-b-0" wire:key="group-{{ $companyId }}">
                    {{ $group->first()['company'] ?? __('supplier_invoices.ui.list.no_supplier') }}
                </div>
                <ul class="divide-y divide-line border-b border-line">
                    @foreach ($group as $row)
                        @php($active = $activeRow === $row['row'])
                        <li class="px-4 py-3" wire:key="row-{{ $row['row'] }}" data-row="{{ $row['key'] }}" @if ($active) aria-busy="false" @endif wire:loading.attr="aria-busy" wire:target="link">
                            <div class="flex flex-wrap items-start gap-3">
                                <div class="min-w-0 flex-1">
                                    <p class="font-semibold [overflow-wrap:anywhere]">{{ $row['text'] }}</p>
                                    <p class="text-[12.5px] text-ink-soft">
                                        {{ trans_choice('supplier_invoices.ui.unmatched.counts', $row['lines'], ['lines' => $row['lines'], 'invoices' => count($row['invoices'])]) }} ·
                                        @foreach (array_slice($row['invoices'], 0, 3) as $number)
                                            @php($target = \App\Models\SupplierInvoice::query()->where('number', $number)->value('id'))
                                            <a href="{{ route('crm.supplier-invoices.show', $target) }}" class="font-mono text-primary hover:underline">{{ $number }}</a>{{ $loop->last ? '' : ',' }}
                                        @endforeach
                                        @if (count($row['invoices']) > 3) +{{ count($row['invoices']) - 3 }}@endif
                                    </p>
                                </div>
                                @if ($row['company_id'] === null)
                                    <p class="text-[12.5px] text-ink-soft sm:max-w-64">{{ __('supplier_invoices.ui.unmatched.no_supplier') }}</p>
                                @elseif (! $active)
                                    <div class="flex flex-wrap gap-2">
                                        @if ($row['suggestion'])
                                            <button type="button" wire:click="choose(@js($row['row']), {{ $row['suggestion']->id }})" class="inline-flex min-h-11 cursor-pointer items-center rounded-full border border-dashed border-primary px-3 text-[12.5px] font-semibold text-primary sm:min-h-8" data-suggestion>
                                                {{ __('supplier_invoices.ui.line.suggestion', ['product' => $row['suggestion']->name, 'sku' => $row['suggestion']->sku]) }}
                                            </button>
                                        @endif
                                        <button type="button" wire:click="choose(@js($row['row']))" data-choose class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-3 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9">{{ __('supplier_invoices.ui.unmatched.choose') }}</button>
                                    </div>
                                @endif
                            </div>
                            @if ($active)
                                @php($picked = $productId ? \App\Models\Product::query()->find($productId) : null)
                                <div class="mt-2 rounded-[11px] border border-line p-3" data-picker>
                                    @if ($picked)<p class="mb-2 text-[13px]" data-picked>{{ $picked->name }} · <span class="font-mono">{{ $picked->sku }}</span></p>@endif
                                    <input type="search" wire:model.live.debounce.250ms="productSearch" x-init="$el.focus()" autocomplete="off" aria-label="{{ __('supplier_invoices.ui.line.product') }}" placeholder="{{ __('supplier_invoices.ui.line.product_search') }}"
                                           class="min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]">
                                    @if ($this->productResults->isNotEmpty())
                                        <ul class="mt-2 max-h-48 divide-y divide-line overflow-y-auto rounded-lg border border-line" role="listbox" aria-label="{{ __('supplier_invoices.ui.line.product') }}">
                                            @foreach ($this->productResults as $result)
                                                @php($archived = $result->status === \App\Enums\ProductStatus::Archived)
                                                <li role="option" aria-selected="{{ $productId === $result->id ? 'true' : 'false' }}" wire:key="u-product-{{ $result->id }}">
                                                    <button type="button" @if (! $archived) wire:click="pick({{ $result->id }})" @endif @disabled($archived) class="flex min-h-11 w-full cursor-pointer items-center gap-2 px-3 text-left text-[13px] hover:bg-muted-bg disabled:cursor-not-allowed disabled:text-ink-soft sm:min-h-9">
                                                        <span class="min-w-0 flex-1 truncate">{{ $result->name }}</span><span class="font-mono text-[12px] text-ink-soft">{{ $result->sku }}</span>
                                                        @if ($archived)<x-crm.badge tone="muted">{{ __('supplier_invoices.ui.archived') }}</x-crm.badge>@endif
                                                    </button>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                    <p class="mt-1 text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.unmatched.no_product_hint') }}</p>
                                    <div class="mt-2 flex flex-wrap justify-end gap-2">
                                        <button type="button" wire:click="cancel" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-[13px] font-semibold hover:bg-muted-bg sm:min-h-9">{{ __('crm.confirm.cancel') }}</button>
                                        <button type="button" wire:click="link" @disabled(! $productId) wire:loading.attr="disabled" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 text-[13px] font-semibold text-white hover:bg-primary-dark disabled:opacity-50 sm:min-h-9" data-action="link">{{ __('supplier_invoices.ui.line.link') }}</button>
                                    </div>
                                </div>
                            @endif
                            @if (isset($rowErrors[$row['row']]))<p class="mt-1 text-[12px] font-semibold text-bad-fg" role="alert">{{ $rowErrors[$row['row']] }}</p>@endif
                        </li>
                    @endforeach
                </ul>
            @endforeach
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-[12.5px] text-ink-soft">
                <span>{{ trans_choice('supplier_invoices.ui.unmatched.footer', $total, ['count' => $total]) }}</span>
                @if ($pages > 1)
                    <span class="flex gap-1.5">
                        <button type="button" wire:click="$set('page', {{ $page - 1 }})" @disabled($page <= 1) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                        <button type="button" wire:click="$set('page', {{ $page + 1 }})" @disabled($page >= $pages) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
                    </span>
                @endif
            </div>
        @endif
    </div>
</div>
