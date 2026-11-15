{{--
    VAT-inclusive totals of a sales document: Total = sum of line amounts, "of which VAT" per rate = sum of
    line VAT, Net = Total - VAT. Pass the stored $document totals and its $items (for the per-rate VAT split).
--}}
@props(['document', 'items'])

@php($vatByRate = $items->groupBy(fn ($item) => (string) (float) $item->vat_rate)->map(fn ($lines) => $lines->sum(fn ($item) => (float) $item->vat_amount))->filter(fn ($vat, $rate) => (float) $rate > 0)->sortKeys())

<dl {{ $attributes->class('grid grid-cols-[1fr_auto] gap-x-4 gap-y-1.5 text-sm sm:text-[13px]') }}>
    <dt class="font-semibold">{{ __('crm.documents.total_incl_vat') }}</dt>
    <dd class="text-right text-base font-bold"><x-crm.money :amount="$document->total" /></dd>
    @foreach ($vatByRate as $rate => $vat)
        <dt class="text-ink-soft" wire:key="vat-rate-{{ $rate }}">{{ __('crm.documents.vat_of_which', ['rate' => $rate]) }}</dt>
        <dd class="text-right text-ink-soft"><x-crm.money :amount="$vat" /></dd>
    @endforeach
    <dt class="text-ink-soft">{{ __('crm.documents.net') }}</dt>
    <dd class="text-right text-ink-soft"><x-crm.money :amount="$document->subtotal" /></dd>
</dl>
