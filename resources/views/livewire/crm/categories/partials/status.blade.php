{{-- Shop visibility: shown, hidden, or hidden because its group is. --}}
@if (! $category->is_active)
    <x-crm.badge tone="muted" data-status="hidden">{{ __('categories.list.hidden') }}</x-crm.badge>
@elseif ($isChild && ! $parent->is_active)
    <x-crm.badge tone="muted" data-status="hidden-by-group">{{ __('categories.list.hidden_by_group') }}</x-crm.badge>
@else
    <x-crm.badge tone="ok" data-status="active">{{ __('categories.list.active') }}</x-crm.badge>
@endif
