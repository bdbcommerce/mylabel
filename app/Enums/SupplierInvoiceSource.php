<?php

namespace App\Enums;

/**
 * How a supplier invoice entered the system.
 */
enum SupplierInvoiceSource: string
{
    case TelegramOcr = 'telegram_ocr';
    case Manual = 'manual';
    case OneC = '1c';
}
