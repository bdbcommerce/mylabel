<?php

namespace App\Enums;

/**
 * How an offer template prints the line Price / Amount columns (user, 2026-10-24): incl. VAT (the default, as
 * before), excl. VAT, or both (excl. first, then incl.). Stored prices stay VAT-inclusive; excl. values are display
 * only (App\Services\Documents\DocumentTotals::netUnitPrice() / netLineTotal()).
 */
enum VatDisplay: string
{
    case Incl = 'incl';
    case Excl = 'excl';
    case Both = 'both';

    public function showsIncl(): bool
    {
        return $this !== self::Excl;
    }

    public function showsExcl(): bool
    {
        return $this !== self::Incl;
    }

    public function label(): string
    {
        return __("crm.settings.editor.vat_display.{$this->value}");
    }
}
