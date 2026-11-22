<?php

namespace App\Enums;

/**
 * How an e-document got its host: the matcher (1C number + STIR) or a person on the e-documents page.
 */
enum EDocumentLinkSource: string
{
    case Auto = 'auto';
    case Manual = 'manual';

    public function label(): string
    {
        return __("e_documents.link_source.{$this->value}");
    }
}
