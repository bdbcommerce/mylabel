{{--
    Products list (S7): search + filters (URL), table from sm, cards below. With products.manage: row ticks, a bulk bar
    (field + value, Apply… → x-crm.confirm-modal with the count), Photos links. Admin: SaaS rates on SaaS products.
--}}
@php
    $selectClass = 'min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base text-ink outline-none focus:border-primary sm:min-h-9 sm:w-auto sm:text-[13px]';
    $chipClass = fn (bool $active) => 'inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border px-3 text-[13px] font-semibold sm:min-h-0 sm:py-1.5 sm:text-[12.5px]'.($active ? ' border-primary bg-primary-light text-primary-dark' : ' border-line bg-white text-ink-soft hover:bg-muted-bg');
    $linkClass = 'inline-flex min-h-11 items-center gap-1 rounded-lg px-2 text-[13px] font-semibold text-primary hover:bg-primary-light sm:min-h-8';
    $products = $this->products;
    $pageIds = $products->getCollection()->pluck('id')->all();
    $pageTicked = $pageIds !== [] && array_diff($pageIds, $selected) === [];
    $bulkOptions = $canManage ? $this->bulkOptions() : [];
    $js = fn ($value) => \Illuminate\Support\Js::from($value);
@endphp
<div>
    <div class="mb-5 flex flex-wrap items-end justify-between gap-4">
        <div>
            <div class="text-[13px] text-ink-soft">{{ __('crm.nav.groups.catalog') }} / {{ __('crm.nav.products') }}</div>
            <h1 class="mt-1 text-[22px] font-bold">{{ __('crm.nav.products') }}</h1>
        </div>
        @if ($canManage)
            <a href="{{ route('crm.products.photos') }}" data-product-photos-link
               class="inline-flex min-h-11 items-center rounded-[9px] border border-line bg-white px-3.5 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('products.images.title') }}</a>
        @endif
    </div>

    @if ($notice)
        <div class="mb-4 rounded-[11px] border border-green-200 bg-ok-bg px-4 py-3 text-sm text-ok-fg" role="status" data-bulk-notice>
            <p>{{ $notice }}</p>
            @if ($skipped !== [])
                <p class="mt-1 font-semibold text-warn-fg">{{ __('products.bulk.skipped_title') }}</p>
                <ul class="mt-1 list-disc pl-5 text-ink" data-bulk-skipped>
                    @foreach ($skipped as $row)
                        <li wire:key="skipped-{{ $row['sku'] }}"><span class="font-mono">{{ $row['sku'] }}</span> — {{ $row['reason'] }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    {{-- Cards until the list itself is 56rem wide (container query), so the table never pushes Links off-screen. --}}
    <div class="@container overflow-hidden rounded-[14px] border border-line bg-white">
        {{-- Toolbar: search + filters --}}
        <div class="flex flex-col gap-2.5 border-b border-line px-3 py-3 sm:px-4.5 sm:py-3.5">
            <div class="flex flex-wrap items-start gap-2.5">
                <div class="w-full sm:w-auto sm:max-w-xs sm:min-w-56 sm:flex-1">
                    <div class="flex items-center gap-2 rounded-[9px] border border-line bg-canvas px-3 text-ink-soft" x-data x-on:click="$refs.search.focus()">
                        <x-crm.icon name="search" :size="14" />
                        <input x-ref="search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('products.list.search') }}"
                               aria-label="{{ __('products.list.search') }}" aria-describedby="products-search-hint" data-product-search
                               class="min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0 sm:py-[7px] sm:text-[13px]">
                    </div>
                    <p id="products-search-hint" @class(['mt-1 text-[12px] text-ink-soft', 'sr-only' => ! $searchTooShort])>{{ __('crm.offer_editor.min_chars') }}</p>
                </div>

                <select wire:model.live="category" aria-label="{{ __('products.list.category') }}" class="{{ $selectClass }}" data-filter="category">
                    <option value="">{{ __('products.list.all_categories') }}</option>
                    @foreach ($this->categories as $categoryOption)
                        <option value="{{ $categoryOption->id }}" wire:key="filter-category-{{ $categoryOption->id }}">{{ $categoryOption->parent_id ? '— ' : '' }}{{ $categoryOption->displayName() }}</option>
                    @endforeach
                </select>

                <select wire:model.live="brand" aria-label="{{ __('products.list.brand') }}" class="{{ $selectClass }}" data-filter="brand">
                    <option value="">{{ __('products.list.all_brands') }}</option>
                    <option value="none">{{ __('products.list.no_brand') }}</option>
                    @foreach ($brands as $brandOption)
                        <option value="{{ $brandOption->id }}" wire:key="filter-brand-{{ $brandOption->id }}">{{ $brandOption->name }}</option>
                    @endforeach
                </select>

                <select wire:model.live="status" aria-label="{{ __('products.list.status') }}" class="{{ $selectClass }}" data-filter="status">
                    <option value="">{{ __('products.list.all_statuses') }}</option>
                    @foreach (\App\Enums\ProductStatus::cases() as $statusOption)
                        <option value="{{ $statusOption->value }}">{{ $statusOption->label() }}</option>
                    @endforeach
                </select>

                <select wire:model.live="badge" aria-label="{{ __('products.list.badge') }}" class="{{ $selectClass }}" data-filter="badge">
                    <option value="">{{ __('products.list.all_badges') }}</option>
                    <option value="none">{{ __('products.list.no_badge') }}</option>
                    @foreach (\App\Enums\ProductBadge::cases() as $badgeOption)
                        <option value="{{ $badgeOption->value }}">{{ $badgeOption->label() }}</option>
                    @endforeach
                </select>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <label class="{{ $chipClass($missingTranslation) }}">
                    <input type="checkbox" wire:model.live="missingTranslation" class="size-4 accent-primary" data-filter="missing"> {{ __('products.list.missing_translation') }}
                </label>
                <label class="{{ $chipClass($noPhoto) }}">
                    <input type="checkbox" wire:model.live="noPhoto" class="size-4 accent-primary" data-filter="nophoto"> {{ __('products.list.no_photo') }}
                </label>
                @if ($this->hasFilters())
                    <button type="button" wire:click="clearFilters" class="inline-flex min-h-11 cursor-pointer items-center px-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-0">{{ __('products.list.clear_filters') }}</button>
                @endif
            </div>
        </div>

        {{-- Bulk bar --}}
        @if ($canManage && $selected !== [])
            @php($bulkValueLabel = $bulkOptions[$bulkValue] ?? null)
            <div class="flex flex-wrap items-end gap-2.5 border-b border-line bg-primary-light/50 px-3 py-3 sm:px-4.5" role="region" aria-label="{{ __('products.bulk.label') }}" data-bulk-bar>
                <p class="w-full text-sm font-semibold sm:w-auto sm:self-center sm:text-[13px]" aria-live="polite" data-selected-count>{{ trans_choice('products.list.selected', count($selected), ['count' => count($selected)]) }}</p>
                <div class="w-full sm:w-auto">
                    <label for="bulk-field" class="mb-1 block text-[12.5px] font-semibold text-ink-soft">{{ __('products.bulk.field') }}</label>
                    <select id="bulk-field" wire:model.live="bulkField" class="{{ $selectClass }}" data-bulk-field>
                        @foreach (\App\Services\Products\ProductEditor::BULK_FIELDS as $field)
                            <option value="{{ $field }}">{{ __("products.bulk.fields.{$field}") }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="w-full sm:w-auto">
                    <label for="bulk-value" class="mb-1 block text-[12.5px] font-semibold text-ink-soft">{{ __('products.bulk.value') }}</label>
                    <select id="bulk-value" wire:model.live="bulkValue" class="{{ $selectClass }}" data-bulk-value wire:key="bulk-value-{{ $bulkField }}">
                        @if (! array_key_exists('', $bulkOptions))
                            <option value="">{{ __('products.bulk.choose') }}</option>
                        @endif
                        @foreach ($bulkOptions as $value => $label)
                            <option value="{{ $value }}" wire:key="bulk-option-{{ $bulkField }}-{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <button type="button" data-action="bulk-apply" @disabled($bulkValueLabel === null)
                        x-on:click="$store.confirm.ask({
                            title: {{ $js(trans_choice('products.bulk.confirm_title', count($selected), ['count' => count($selected), 'field' => mb_strtolower(__("products.bulk.fields.{$bulkField}"))])) }},
                            body: {{ $js(__('products.bulk.confirm_body', ['value' => $bulkValueLabel ?? ''])) }},
                            confirm: {{ $js(__('products.bulk.confirm')) }},
                            busy: {{ $js(__('products.bulk.busy')) }},
                            summary: [[{{ $js(__("products.bulk.fields.{$bulkField}")) }}, {{ $js($bulkValueLabel ?? '') }}]],
                            action: () => $wire.applyBulk(),
                        })"
                        class="inline-flex min-h-11 w-full cursor-pointer items-center justify-center rounded-[9px] bg-primary px-4 text-[15px] font-semibold text-white hover:bg-primary-dark disabled:cursor-default disabled:opacity-50 sm:min-h-9 sm:w-auto sm:text-[13px]">
                    {{ __('products.bulk.apply') }}
                </button>
                <button type="button" wire:click="clearSelection" class="inline-flex min-h-11 cursor-pointer items-center px-1 text-[13px] font-semibold text-primary hover:underline sm:min-h-9">{{ __('products.list.clear_selection') }}</button>
            </div>
        @endif

        @if ($products->isEmpty())
            @if ($this->hasFilters())
                <div class="px-4 py-12 text-center" data-empty="filtered">
                    <p class="font-semibold">{{ __('products.list.no_match') }}</p>
                    <button type="button" wire:click="clearFilters" class="mt-3 inline-flex min-h-11 cursor-pointer items-center rounded-[9px] border border-line bg-white px-4 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">{{ __('products.list.clear_filters') }}</button>
                </div>
            @else
                <x-crm.empty-state icon="products" :title="__('products.list.empty_title')" :hint="__('products.list.empty_hint')" />
            @endif
        @else
            {{-- Phones: cards --}}
            <ul class="divide-y divide-line @4xl:hidden">
                @if ($canManage)
                    <li class="px-3 py-2">
                        <label class="inline-flex min-h-11 cursor-pointer items-center gap-3 text-sm font-semibold">
                            <input type="checkbox" wire:click="togglePage" @checked($pageTicked) class="size-5 accent-primary"> {{ __('products.list.select_page') }}
                        </label>
                    </li>
                @endif
                @foreach ($products as $product)
                    <li wire:key="product-card-{{ $product->id }}" class="flex gap-3 px-3 py-3" data-product-card="{{ $product->id }}">
                        @if ($canManage)
                            <label class="flex size-11 flex-none cursor-pointer items-center justify-center">
                                <input type="checkbox" wire:model.live="selected" value="{{ $product->id }}" class="size-5 accent-primary" aria-label="{{ __('products.list.select_row', ['name' => $product->name]) }}">
                            </label>
                        @endif
                        <div class="min-w-0 flex-1">
                            <a href="{{ route('crm.products.show', $product) }}" class="flex min-h-11 items-center text-[15px] font-semibold break-words text-primary hover:underline" data-product-link="{{ $product->id }}">{{ $product->name }}</a>
                            <div class="mt-0.5 font-mono text-[13px] text-ink-soft">{{ $product->sku }}</div>
                            <div class="mt-0.5 text-[13px] text-ink-soft">{{ $product->category?->displayName() ?? __('products.form.no_category') }}@if ($product->brand) · {{ $product->brand->name }}@endif</div>
                            <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                <x-crm.badge :tone="$product->status->tone()">{{ $product->status->label() }}</x-crm.badge>
                                @if ($product->badge)<x-crm.badge tone="info">{{ $product->badge->label() }}</x-crm.badge>@endif
                                <x-crm.lang-chips :states="collect(config('crm.locales'))->mapWithKeys(fn ($locale) => [$locale => $product->textState($locale)])->all()" />
                            </div>
                            @include('livewire.crm.products.partials.row-links', ['product' => $product])
                        </div>
                    </li>
                @endforeach
            </ul>

            {{-- sm and up: table --}}
            <div class="hidden overflow-x-auto @4xl:block">
                <table class="w-full border-collapse text-[13px]">
                    <thead>
                        <tr>
                            @if ($canManage)
                                <th class="w-10 border-b border-line py-2.5 pl-4.5">
                                    <input type="checkbox" wire:click="togglePage" @checked($pageTicked) class="size-4 cursor-pointer accent-primary" aria-label="{{ __('products.list.select_page') }}" data-select-page>
                                </th>
                            @endif
                            @foreach (['product', 'status', 'languages', 'price', 'links'] as $column)
                                <th @class(['border-b border-line px-4.5 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-ink-soft uppercase', 'text-right' => $column === 'price', 'text-left' => $column !== 'price'])>{{ __("products.list.columns.{$column}") }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($products as $product)
                            @php($photo = $product->images->first())
                            <tr wire:key="product-row-{{ $product->id }}" @class(['border-b border-line last:border-b-0 hover:bg-canvas', 'bg-primary-light/40' => in_array($product->id, $selected, true)]) data-product-row="{{ $product->id }}">
                                @if ($canManage)
                                    <td class="py-3 pl-4.5">
                                        <input type="checkbox" wire:model.live="selected" value="{{ $product->id }}" class="size-4 cursor-pointer accent-primary" aria-label="{{ __('products.list.select_row', ['name' => $product->name]) }}" data-select-row="{{ $product->id }}">
                                    </td>
                                @endif
                                <td class="px-4.5 py-3">
                                    <div class="flex items-center gap-3">
                                        <span class="flex size-10 flex-none items-center justify-center overflow-hidden rounded-lg border border-line bg-canvas text-ink-soft">
                                            @if ($photo)
                                                <img src="{{ $photo->url() }}" alt="" class="size-full object-contain" loading="lazy">
                                            @else
                                                <x-crm.icon name="image" :size="16" />
                                            @endif
                                        </span>
                                        <div class="min-w-0">
                                            <a href="{{ route('crm.products.show', $product) }}" class="font-semibold break-words text-primary hover:underline" data-product-link="{{ $product->id }}">{{ $product->name }}</a>
                                            <div class="font-mono text-xs text-ink-soft">{{ $product->sku }}@if ($product->brand) <span class="font-sans">· {{ $product->brand->name }}</span>@endif</div>
                                            <div class="text-xs text-ink-soft">{{ $product->category?->displayName() ?? __('products.form.no_category') }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4.5 py-3">
                                    <div class="flex flex-wrap items-center gap-1">
                                        <x-crm.badge :tone="$product->status->tone()">{{ $product->status->label() }}</x-crm.badge>
                                        @if ($product->badge)<x-crm.badge tone="info">{{ $product->badge->label() }}</x-crm.badge>@endif
                                    </div>
                                </td>
                                <td class="px-4.5 py-3"><x-crm.lang-chips :states="collect(config('crm.locales'))->mapWithKeys(fn ($locale) => [$locale => $product->textState($locale)])->all()" /></td>
                                <td class="px-4.5 py-3 text-right whitespace-nowrap"><x-crm.money :amount="$product->base_price" /></td>
                                <td class="px-3 py-2">@include('livewire.crm.products.partials.row-links', ['product' => $product])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line px-3 py-3 text-[13px] text-ink-soft sm:px-4.5 sm:text-[12.5px]">
            <span>{{ __('crm.list.showing', ['from' => $products->firstItem() ?? 0, 'to' => $products->lastItem() ?? 0, 'total' => $products->total()]) }}</span>
            <div class="flex gap-1.5">
                <button type="button" wire:click="previousPage" @disabled($products->onFirstPage())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.previous') }}">
                    <x-crm.icon name="chevron-left" :size="14" />
                </button>
                <button type="button" wire:click="nextPage" @disabled(! $products->hasMorePages())
                        class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white disabled:cursor-default disabled:opacity-40 sm:size-[30px] sm:rounded-[7px]"
                        aria-label="{{ __('crm.list.next') }}">
                    <x-crm.icon name="chevron-right" :size="14" />
                </button>
            </div>
        </div>
    </div>
</div>
