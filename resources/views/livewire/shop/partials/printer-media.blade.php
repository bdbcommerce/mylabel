{{-- "What media this printer takes" box (product page, consumables finder). $printer: App\Models\LabelPrinterSpec. --}}
@php($fmt = fn ($value) => \App\Services\Shop\ProductSpecs::formatNumber((float) $value))
<div class="req-box" data-shop-printer-media>
    <h3>{{ __('shop.product.printer_media') }}</h3>
    <ul>
        <li>{{ __('shop.product.printer_labels_req', [
            'width' => $fmt($printer->max_media_width_mm),
            'cores' => collect($printer->accepted_core_mm ?? [])->map(fn ($core) => $fmt($core))->implode(' / '),
            'diameter' => $fmt($printer->max_roll_diameter_mm),
        ]) }}</li>
        <li>{{ $printer->takesRibbon() ? __('shop.product.printer_ribbon_req', [
            'width' => $fmt($printer->ribbon_max_width_mm),
            'length' => $fmt($printer->ribbon_max_length_m),
            'core' => $fmt($printer->ribbon_core_mm),
            'winding' => strtoupper(implode(' / ', $printer->ribbon_windings ?? [])),
        ]) : __('shop.product.printer_no_ribbon') }}</li>
    </ul>
</div>
