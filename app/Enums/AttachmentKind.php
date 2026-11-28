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
    // S12b: finance's source document for a settlement (B9) and a write-off's supporting document (§8.9), private disk.
    case SettlementSource = 'settlement_source';
    case WriteoffDocument = 'writeoff_document';
    // S14: photos of the signed service handover slip (≤ 3), private disk.
    case HandoverSlip = 'handover_slip';
    // S15: tender documents (PDF, DOC/DOCX, XLS/XLSX, JPG/PNG, ZIP; ≤ 20 per tender), private disk.
    case TenderFile = 'tender_file';
    case Other = 'other';
}
