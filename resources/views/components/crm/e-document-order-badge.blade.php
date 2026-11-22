{{--
    An order's e-document summary (S13b review §8): worst wins over its deliveries' and invoices' current documents —
    any rejected → "Mijoz rad etdi (n)", else any waiting → "Imzo kutilmoqda (n)", else "Mijoz imzoladi (n)". The title
    lists each one. n = documents found, never "all expected".
--}}
@props(['summary'])

@if ($summary)
    <x-crm.badge :tone="$summary['tone']" data-e-document-order="{{ $summary['state'] }}"
                 title="{{ collect($summary['items'])->map(fn ($item) => $item['host'].': '.\App\Services\EDocuments\EDocumentDisplay::badgeText($item['document']))->implode('; ') }}">
        {{ __('e_documents.order.'.$summary['state'], ['count' => $summary['count']]) }}
    </x-crm.badge>
@endif
