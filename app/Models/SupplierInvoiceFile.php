<?php

namespace App\Models;

use Database\Factories\SupplierInvoiceFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One page of a supplier invoice, kept only as Telegram ids (user U7, 2026-11-20): the intake group's message is the
 * archive and the CRM opens the file on demand through getFile. telegram_file_unique_id is the duplicate check.
 */
#[Fillable([
    'supplier_invoice_id', 'page_no', 'telegram_chat_id', 'telegram_message_id', 'telegram_file_id',
    'telegram_file_unique_id', 'mime', 'size', 'original_name',
])]
class SupplierInvoiceFile extends Model
{
    /** @use HasFactory<SupplierInvoiceFileFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page_no' => 'integer',
            'telegram_chat_id' => 'integer',
            'telegram_message_id' => 'integer',
            'size' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SupplierInvoice, $this>
     */
    public function supplierInvoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class);
    }
}
