{{-- Earlier / later among siblings and Edit (categories.manage); ordering is off while searching. --}}
@php($name = $category->displayName())
@if ($reorder)
    <button type="button" wire:click="move({{ $category->id }}, -1)" @disabled($position === 0) data-action="move-up-{{ $category->id }}"
            aria-label="{{ __('categories.list.move_up', ['name' => $name]) }}" title="{{ __('categories.list.move_up', ['name' => $name]) }}"
            class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9">
        <x-crm.icon name="chevron-down" :size="16" class="rotate-180" />
    </button>
    <button type="button" wire:click="move({{ $category->id }}, 1)" @disabled($position === $siblings->count() - 1) data-action="move-down-{{ $category->id }}"
            aria-label="{{ __('categories.list.move_down', ['name' => $name]) }}" title="{{ __('categories.list.move_down', ['name' => $name]) }}"
            class="flex size-11 cursor-pointer items-center justify-center rounded-[9px] border border-line bg-white hover:bg-muted-bg disabled:cursor-default disabled:opacity-40 sm:size-9">
        <x-crm.icon name="chevron-down" :size="16" />
    </button>
@endif
@if ($canManage)
    <a href="{{ route('crm.categories.edit', $category) }}" data-action="edit-{{ $category->id }}"
       aria-label="{{ __('categories.list.edit_named', ['name' => $name]) }}"
       class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
        <x-crm.icon name="edit" :size="15" /> {{ __('categories.list.edit') }}
    </a>
@endif
