<?php

namespace App\Enums;

/**
 * E-faktura kind: the original, a corrected one (исправленный) or an additional one (дополнительный).
 */
enum EDocumentSubtype: string
{
    case Original = 'original';
    case Corrected = 'corrected';
    case Additional = 'additional';

    public function label(): string
    {
        return __("e_documents.subtype.{$this->value}");
    }
}
