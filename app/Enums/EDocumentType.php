<?php

namespace App\Enums;

/**
 * E-document types in S13b scope (review §10): e-faktura (VAT invoice, incl. corrected / additional), e-act
 * (services) and e-TTN (waybill). An e-TTN belongs to a delivery only; e-faktura and e-act to a delivery or a
 * client invoice.
 */
enum EDocumentType: string
{
    case Faktura = 'faktura';
    case Act = 'act';
    case Ttn = 'ttn';

    public function label(): string
    {
        return __("e_documents.type.{$this->value}");
    }

    public function linksToInvoices(): bool
    {
        return $this !== self::Ttn;
    }
}
