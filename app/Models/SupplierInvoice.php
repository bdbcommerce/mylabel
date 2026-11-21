<?php

namespace App\Models;

use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceRejectReason;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Database\Factories\SupplierInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Bill a goods supplier sends us (S13): taken from the intake Telegram group (bot), uploaded or keyed in the CRM.
 * Statuses go only through App\Services\Documents\SupplierInvoiceWorkflow; partially_paid / paid are derived from
 * active allocations of confirmed outgoing 1C payments (App\Services\Payments\SupplierInvoicePayments). Lines are
 * matched at PO-line level against received-not-invoiced qty (App\Services\Documents\SupplierInvoiceMatcher).
 * Files stay in Telegram (supplier_invoice_files keeps only the ids). Never deleted: rejected keeps the trail.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'purchase_order_id', 'supplier_number',
    'supplier_date', 'supplier_name_read', 'supplier_tax_id', 'supplier_bank_account', 'supplier_bank_mfo',
    'declared_total', 'source', 'parse_state', 'parse_error', 'parsed_at', 'ocr_payload', 'ocr_confidence',
    'telegram_sender_id', 'telegram_sender_name', 'telegram_media_group_id', 'submitted_by', 'review_reasons',
    'duplicate_of_id', 'is_prepayment', 'prepayment_reason', 'prepayment_marked_by', 'prepayment_marked_at',
    'goods_received_at', 'goods_mismatch', 'edited_by', 'edited_at', 'preparer_ids', 'bank_confirmed_by', 'bank_confirmed_at', 'matched_by', 'matched_at', 'has_exceptions', 'exceptions_comment',
    'approved_by', 'approved_at', 'auto_approved', 'approved_anyway', 'approve_anyway_reason', 'self_approved',
    'rejected_by', 'rejected_at', 'reject_reason_code', 'reject_reason_text', 'due_date', 'currency', 'exchange_rate',
    'exchange_rate_date', 'subtotal', 'vat_total', 'total', 'paid_total', 'notes', 'external_1c_id',
    'external_1c_number', 'sync_state', 'sync_attempts', 'sync_next_attempt_at', 'synced_at',
])]
class SupplierInvoice extends Model
{
    /** @use HasFactory<SupplierInvoiceFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Before a person (or the clean check) has confirmed it: editable, RNI not taken.
     */
    public const OPEN_STATUSES = [SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview];

    /**
     * Confirmed and later: its qty counts as invoiced (takes RNI) and its supplier number is committed.
     */
    public const COMMITTED_STATUSES = [SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::PartiallyPaid, SupplierInvoiceStatus::Paid];

    /**
     * Approved for payment and not paid in full: outgoing payments may be allocated to it.
     */
    public const PAYABLE_STATUSES = [SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::PartiallyPaid];

    protected static function booted(): void
    {
        static::saving(function (SupplierInvoice $invoice): void {
            $invoice->supplier_number_key = self::numberKey($invoice->supplier_number);
            $invoice->supplier_year = $invoice->supplier_date?->year;
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'supplier_date' => 'date',
            'declared_total' => 'decimal:2',
            'parsed_at' => 'datetime',
            'ocr_payload' => 'array',
            'ocr_confidence' => 'decimal:2',
            'review_reasons' => 'array',
            'is_prepayment' => 'boolean',
            'prepayment_marked_at' => 'datetime',
            'goods_received_at' => 'datetime',
            'goods_mismatch' => 'array',
            'edited_at' => 'datetime',
            'preparer_ids' => 'array',
            'bank_confirmed_at' => 'datetime',
            'matched_at' => 'datetime',
            'has_exceptions' => 'boolean',
            'approved_at' => 'datetime',
            'auto_approved' => 'boolean',
            'approved_anyway' => 'boolean',
            'self_approved' => 'boolean',
            'rejected_at' => 'datetime',
            'due_date' => 'date',
            'exchange_rate' => 'decimal:6',
            'exchange_rate_date' => 'date',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_total' => 'decimal:2',
            'sync_next_attempt_at' => 'datetime',
            'synced_at' => 'datetime',
            'status' => SupplierInvoiceStatus::class,
            'source' => SupplierInvoiceSource::class,
            'parse_state' => SupplierInvoiceParseState::class,
            'reject_reason_code' => SupplierInvoiceRejectReason::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * The duplicate key of a supplier's invoice number (review §5): trimmed, upper case, no spaces; leading zeros kept.
     */
    public static function numberKey(?string $number): ?string
    {
        $key = mb_strtoupper(preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $number));

        return $key === '' ? null : mb_substr($key, 0, 64);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function committed(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::COMMITTED_STATUSES);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notRejected(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), '!=', SupplierInvoiceStatus::Rejected);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function isCommitted(): bool
    {
        return in_array($this->status, self::COMMITTED_STATUSES, true);
    }

    public function isUzs(): bool
    {
        return strtoupper((string) $this->currency) === 'UZS';
    }

    /**
     * Who prepared it (SoD, review §8): everyone who ever created it, posted it (CRM user behind the Telegram sender),
     * edited it, linked a line, confirmed the match or marked / unmarked prepayment (preparer_ids, kept through send back). None of them approves it (sole admin excepted).
     */
    public function isPreparedBy(User $user): bool
    {
        return in_array($user->id, $this->preparers(), true);
    }

    /**
     * @return list<int>
     */
    public function preparers(): array
    {
        return array_values(array_unique(array_map('intval', array_filter([
            ...(array) $this->preparer_ids, $this->created_by, $this->submitted_by, $this->edited_by, $this->matched_by, $this->prepayment_marked_by,
        ]))));
    }

    public function remaining(): float
    {
        return max(0.0, (float) $this->total - (float) $this->paid_total);
    }

    /**
     * A prepaid invoice whose goods haven't all arrived yet ("receipt pending").
     */
    public function awaitsGoods(): bool
    {
        return $this->is_prepayment && $this->goods_received_at === null && $this->isCommitted();
    }

    /**
     * Rejected or reopened after 1C got it: the CRM never sends that, staff cancel it in 1C by hand.
     */
    public function needsManualOneCCancel(): bool
    {
        return filled($this->external_1c_id) && ! in_array($this->status, [SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::PartiallyPaid, SupplierInvoiceStatus::Paid], true);
    }

    /**
     * Record $user as a preparer (not saved).
     */
    public function addPreparer(?User $user): void
    {
        if ($user !== null) {
            $this->preparer_ids = array_values(array_unique([...array_map('intval', (array) $this->preparer_ids), $user->id]));
        }
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function matcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'matched_by');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    /**
     * @return HasMany<SupplierInvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SupplierInvoiceItem::class)->orderBy('line_no');
    }

    /**
     * @return HasMany<SupplierInvoiceFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(SupplierInvoiceFile::class)->orderBy('page_no');
    }

    /**
     * @return MorphMany<PaymentAllocation, $this>
     */
    public function allocations(): MorphMany
    {
        return $this->morphMany(PaymentAllocation::class, 'allocatable');
    }

    /**
     * @return MorphToMany<Payment, $this>
     */
    public function payments(): MorphToMany
    {
        return $this->morphToMany(Payment::class, 'allocatable', 'payment_allocations')
            ->withPivot('amount')
            ->withTimestamps();
    }
}
