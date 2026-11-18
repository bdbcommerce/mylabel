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
    // The scan of a signed investment agreement (S12b G8), private disk.
    case SignedAgreement = 'signed_agreement';
    case Other = 'other';
}
