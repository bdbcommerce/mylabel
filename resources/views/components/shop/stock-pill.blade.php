@props(['state'])
{{-- Stock flag (user, 2026-10-24): "In stock" / "On order" only, never a quantity; services aren't stocked.
     $state: in | order | service (App\Services\Shop\ProductCards::stockState()). --}}
<span {{ $attributes->class(['pill', 'pill-ok' => $state === 'in', 'pill-muted' => $state !== 'in']) }} data-stock="{{ $state }}">
    @if ($state !== 'service')<span class="dot" aria-hidden="true"></span>@endif{{ __("shop.stock.{$state}") }}
</span>
