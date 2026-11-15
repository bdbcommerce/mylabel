@props(['badge'])
{{-- The product's one optional marketing badge (App\Enums\ProductBadge, CRM-owned; user, 2026-10-31) in the photo's
     corner: product cards (category, search, finder) and the product page, never Compare. Colours per theme:
     --c-accent / --c-badge-new-* / --c-badge-rec-* (all at least 4.5:1). --}}
@if ($badge instanceof \App\Enums\ProductBadge)
    <span {{ $attributes->class(['badge', 'badge-'.$badge->value]) }} data-badge="{{ $badge->value }}">{{ $badge->label() }}</span>
@endif
