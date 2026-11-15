{{--
    The address snapshot's map link (Yandex Maps search with the address text, new tab; addresses have no coordinates)
    and the contact's call link (tel:). 44px targets on phones.
--}}
@if ($delivery->address_text)
    <a href="https://yandex.uz/maps/?text={{ rawurlencode($delivery->address_text) }}" target="_blank" rel="noopener noreferrer" data-map-link
       aria-label="{{ __('deliveries.ui.map_aria', ['address' => $delivery->address_text]) }}"
       class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold text-primary hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
        <x-crm.icon name="map-pin" :size="15" /> {{ __('deliveries.ui.map') }}
    </a>
@endif
@if ($delivery->contact_phone)
    @php($phone = \App\Services\Settings\CompanyDetails::formatPhone(preg_replace('/\D+/', '', $delivery->contact_phone)) ?? $delivery->contact_phone)
    <a href="tel:+{{ preg_replace('/\D+/', '', $delivery->contact_phone) }}" data-call-link
       aria-label="{{ __('deliveries.ui.call_aria', ['name' => $delivery->contact_name ?? '', 'phone' => $phone]) }}"
       class="inline-flex min-h-11 items-center gap-1.5 rounded-[9px] border border-line bg-white px-3 text-sm font-semibold text-primary hover:bg-muted-bg sm:min-h-9 sm:text-[13px]">
        <x-crm.icon name="phone" :size="15" /> {{ $phone }}
    </a>
@endif
