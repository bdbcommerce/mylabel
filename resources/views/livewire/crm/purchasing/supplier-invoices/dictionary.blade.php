<div>
    <div class="mb-4">
        <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.purchasing') }} / {{ __('crm.nav.supplier-invoices') }}</div>
        <h1 class="mt-1 text-[22px] font-bold">{{ __('supplier_invoices.ui.tabs.dictionary') }}</h1>
        <p class="mt-1 text-[13px] text-ink-soft">{{ __('supplier_invoices.ui.dictionary.intro') }}</p>
    </div>

    @include('livewire.crm.purchasing.supplier-invoices.partials.tabs', ['current' => 'dictionary'])

    <div aria-live="polite">
        @if ($notice)<div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-notice>{{ $notice }}</div>@endif
    </div>

    <div class="mb-3 flex flex-wrap gap-2">
        <select wire:model.live="supplier" aria-label="{{ __('supplier_invoices.ui.header.supplier') }}" class="min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base sm:w-72 sm:min-h-9 sm:text-[13px]">
            <option value="">{{ __('supplier_invoices.ui.dictionary.all_suppliers') }}</option>
            @foreach ($this->suppliers as $option)
                <option value="{{ $option['id'] }}">{{ $option['name'] }} ({{ $option['count'] }})</option>
            @endforeach
        </select>
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('supplier_invoices.ui.dictionary.search') }}" aria-label="{{ __('supplier_invoices.ui.dictionary.search') }}"
               class="min-h-11 w-full rounded-[9px] border border-line bg-white px-3 text-base sm:w-72 sm:min-h-9 sm:text-[13px]">
    </div>

    @php($allSuppliers = $supplier === '')
    @php($when = fn ($user, $at) => $at ? ($user?->name ?? '—').' · '.$at->translatedFormat('j M Y H:i') : '—')
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        @if ($this->entries->isEmpty())
            <p class="px-4 py-12 text-center font-semibold" data-empty>{{ __('supplier_invoices.ui.dictionary.empty') }}</p>
        @else
            <ul class="divide-y divide-line">
                @foreach ($this->entries as $entry)
                    @php($archived = $entry->product && ($entry->product->status === \App\Enums\ProductStatus::Archived || $entry->product->trashed()))
                    <li class="grid gap-x-4 gap-y-1 px-4 py-3 text-[13px] @3xl:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)_minmax(0,1.6fr)_minmax(0,1fr)_minmax(0,1fr)_auto] @3xl:items-center" wire:key="alias-{{ $entry->id }}" data-alias="{{ $entry->id }}">
                        <span @class(['text-ink-soft', '@3xl:hidden' => ! $allSuppliers])>{{ $allSuppliers ? $entry->company?->displayName() : '' }}</span>
                        <span class="font-semibold [overflow-wrap:anywhere]">{{ $entry->text }}</span>
                        <span>{{ $entry->product?->name ?? '—' }} <span class="font-mono text-[12px] text-ink-soft">{{ $entry->product?->sku }}</span>@if ($archived) <x-crm.badge tone="muted" data-archived>{{ __('supplier_invoices.ui.archived') }}</x-crm.badge>@endif</span>
                        <span class="text-[12px] text-ink-soft"><span class="@3xl:hidden">{{ __('supplier_invoices.ui.dictionary.added') }}: </span>{{ $when($entry->creator, $entry->created_at) }}</span>
                        <span class="text-[12px] text-ink-soft"><span class="@3xl:hidden">{{ __('supplier_invoices.ui.dictionary.changed') }}: </span>{{ $entry->updated_by && $entry->updated_at?->ne($entry->created_at) ? $when($entry->updater, $entry->updated_at) : '—' }}</span>
                        <x-crm.row-menu :label="__('supplier_invoices.ui.dictionary.actions')" class="justify-self-end">
                            <x-crm.row-menu-item data-action="edit-{{ $entry->id }}" wire:click="edit({{ $entry->id }})">{{ __('supplier_invoices.ui.dictionary.edit') }}</x-crm.row-menu-item>
                            <x-crm.row-menu-item danger data-action="delete-{{ $entry->id }}" x-on:click="$store.confirm.ask({ title: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.dictionary.delete_title')) }}, body: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.dictionary.delete_body', ['text' => $entry->text, 'product' => $entry->product?->name ?? '—'])) }}, confirm: {{ \Illuminate\Support\Js::from(__('supplier_invoices.ui.dictionary.delete')) }}, busy: {{ \Illuminate\Support\Js::from(__('crm.confirm.working')) }}, tone: 'danger', action: () => $wire.delete({{ $entry->id }}) })">{{ __('supplier_invoices.ui.dictionary.delete') }}</x-crm.row-menu-item>
                        </x-crm.row-menu>
                    </li>
                @endforeach
            </ul>
        @endif
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[12.5px] text-ink-soft sm:px-4.5">
            <span>{{ __('crm.list.showing', ['from' => $this->entries->firstItem() ?? 0, 'to' => $this->entries->lastItem() ?? 0, 'total' => $this->entries->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($this->entries->onFirstPage()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.previous') }}"><x-crm.icon name="chevron-left" :size="14" /></button>
                <button type="button" wire:click="nextPage" @disabled(! $this->entries->hasMorePages()) class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:opacity-40 sm:size-[30px]" aria-label="{{ __('crm.list.next') }}"><x-crm.icon name="chevron-right" :size="14" /></button>
            </div>
        </div>
    </div>

    @if ($editId !== null)
        @php($entry = \App\Models\SupplierProductAlias::query()->with('company')->find($editId))
        @php($picked = $productId ? \App\Models\Product::withTrashed()->find($productId) : null)
        <div class="fixed inset-0 z-[70] flex items-end justify-center sm:items-center sm:p-4" x-data x-on:keydown.escape.stop="$wire.closeEdit()" data-edit-dialog>
            <div class="absolute inset-0 bg-ink/45" aria-hidden="true" wire:click="closeEdit"></div>
            <form wire:submit="saveEdit" role="dialog" aria-modal="true" aria-labelledby="alias-edit-title" x-trap.inert.noscroll="true"
                  class="relative w-full rounded-t-2xl bg-white px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-2xl sm:max-w-[520px] sm:rounded-2xl">
                <h2 id="alias-edit-title" class="text-[17px] font-bold">{{ __('supplier_invoices.ui.dictionary.edit_title') }}</h2>
                <p class="mt-1 text-[13px] text-ink-soft [overflow-wrap:anywhere]">{{ $entry?->company?->displayName() }} · «{{ $entry?->text }}»</p>
                @if ($picked)<p class="mt-3 text-[13px] font-semibold" data-picked>{{ $picked->name }} · <span class="font-mono">{{ $picked->sku }}</span></p>@endif
                <label for="alias-product" class="mt-3 mb-1 block text-[13px] font-semibold">{{ __('supplier_invoices.ui.line.product') }}</label>
                <input id="alias-product" type="search" wire:model.live.debounce.250ms="productSearch" autocomplete="off" placeholder="{{ __('supplier_invoices.ui.line.product_search') }}" class="min-h-11 w-full rounded-lg border border-line bg-white px-3 text-base sm:min-h-9 sm:text-[13px]">
                @if ($this->productResults->isNotEmpty())
                    <ul class="mt-2 max-h-48 divide-y divide-line overflow-y-auto rounded-lg border border-line" role="listbox" aria-label="{{ __('supplier_invoices.ui.line.product') }}">
                        @foreach ($this->productResults as $result)
                            @php($archived = $result->status === \App\Enums\ProductStatus::Archived)
                            <li role="option" aria-selected="{{ $productId === $result->id ? 'true' : 'false' }}" wire:key="d-product-{{ $result->id }}">
                                <button type="button" @if (! $archived) wire:click="pick({{ $result->id }})" @endif @disabled($archived) class="flex min-h-11 w-full cursor-pointer items-center gap-2 px-3 text-left text-[13px] hover:bg-muted-bg disabled:cursor-not-allowed disabled:text-ink-soft sm:min-h-9">
                                    <span class="min-w-0 flex-1 truncate">{{ $result->name }}</span><span class="font-mono text-[12px] text-ink-soft">{{ $result->sku }}</span>
                                    @if ($archived)<x-crm.badge tone="muted">{{ __('supplier_invoices.ui.archived') }}</x-crm.badge>@endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @error('product')<p class="mt-1 text-[12px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                <p class="mt-2 text-[12.5px] text-ink-soft">{{ __('supplier_invoices.ui.dictionary.edit_hint') }}</p>
                <div class="mt-4 flex flex-wrap justify-end gap-2">
                    <button type="button" wire:click="closeEdit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 font-semibold hover:bg-muted-bg">{{ __('crm.confirm.cancel') }}</button>
                    <button type="submit" class="inline-flex min-h-11 cursor-pointer items-center rounded-[9px] bg-primary px-4 font-semibold text-white hover:bg-primary-dark" data-action="save-alias">{{ __('purchasing.actions.save') }}</button>
                </div>
            </form>
        </div>
    @endif
</div>
