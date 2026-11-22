{{--
    E-document badges of one delivery / client invoice (S13b): one per type, from the current document of that type
    (App\Services\EDocuments\EDocumentDisplay::current). "E-faktura: Mijoz imzoladi · 12.11.2026 14:30"; waiting =
    info, signed = ok, rejected = bad, tracking stopped (60 days) = warn. $dated: false in tight list rows.
    Never shows money (delivery screens).
--}}
@props(['documents', 'dated' => true])

@foreach ($documents as $document)
    <x-crm.badge :tone="\App\Services\EDocuments\EDocumentDisplay::tone($document)" data-e-document-badge="{{ $document->type->value }}:{{ $document->isTrackingStopped() ? 'stopped' : $document->status->value }}"
                 title="{{ $document->number }}">{{ \App\Services\EDocuments\EDocumentDisplay::badgeText($document, $dated) }}</x-crm.badge>
@endforeach
