<?php

namespace App\Enums;

/**
 * What an attached file is.
 */
enum AttachmentKind: string
{
    case InvoicePhoto = 'invoice_photo';
    case SignedDeliveryNote = 'signed_delivery_note';
    case IntakePhoto = 'intake_photo';
    case Other = 'other';
}
