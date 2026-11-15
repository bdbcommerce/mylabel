{{-- One category of the tree: $layout 'card' (phones, <li>) or 'row' (table). $parent is null for a group. --}}
@php
    $isChild = $parent !== null;
    $position = $siblings->search(fn ($sibling) => $sibling->id === $category->id);
    $productsText = trans_choice('categories.list.products', $category->products_count, ['count' => $category->products_count]);
    $subtreeText = ! $isChild && $category->children->isNotEmpty()
        ? __('categories.list.with_subcategories', ['count' => $category->products_count + (int) $category->subcategory_products_count])
        : null;
    $partials = ['category' => $category, 'parent' => $parent, 'isChild' => $isChild, 'position' => $position, 'siblings' => $siblings, 'reorder' => $reorder, 'canManage' => $canManage, 'locales' => $locales];
@endphp

@if ($layout === 'card')
    <li wire:key="category-card-{{ $category->id }}" @class(['flex flex-col gap-2 px-3 py-3 sm:px-4.5', 'bg-canvas/60' => $isChild]) data-category="{{ $category->id }}">
        @include('livewire.crm.categories.partials.name', $partials)
        <div @class(['flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-ink-soft', 'pl-6 sm:pl-8' => $isChild])>
            <span data-products="{{ $category->products_count }}">{{ $productsText }}</span>
            @if ($subtreeText)<span>{{ $subtreeText }}</span>@endif
            @include('livewire.crm.categories.partials.status', $partials)
        </div>
        @if ($canManage)
            <div @class(['flex flex-wrap items-center gap-1.5', 'pl-6 sm:pl-8' => $isChild])>
                @include('livewire.crm.categories.partials.actions', $partials)
            </div>
        @endif
    </li>
@else
    <tr wire:key="category-row-{{ $category->id }}" @class(['border-b border-line last:border-b-0', 'bg-canvas/60' => $isChild]) data-category="{{ $category->id }}">
        <td class="px-3 py-2.5 align-middle">@include('livewire.crm.categories.partials.name', $partials)</td>
        <td class="px-3 py-2.5 text-right align-middle whitespace-nowrap tabular-nums" data-products="{{ $category->products_count }}">
            {{ $category->products_count }}
            @if ($subtreeText)<span class="block text-xs text-ink-soft">{{ $subtreeText }}</span>@endif
        </td>
        <td class="px-3 py-2.5 align-middle">@include('livewire.crm.categories.partials.status', $partials)</td>
        <td class="px-3 py-2.5 align-middle">
            <div class="flex items-center justify-end gap-1.5">
                @include('livewire.crm.categories.partials.actions', $partials)
            </div>
        </td>
    </tr>
@endif
