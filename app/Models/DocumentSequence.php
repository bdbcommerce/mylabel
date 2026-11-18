<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\DocumentSequenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Per-type, per-year counter behind readable document numbers (ORD-2026-000123) and the sales contract numbers
 * (type sales_contract: a plain per-year number, formatted by ContractNumberFormat; its next value is editable in
 * Settings → Contracts).
 */
#[Fillable([
    'document_type', 'period', 'prefix', 'last_number',
])]
class DocumentSequence extends Model
{
    /** @use HasFactory<DocumentSequenceFactory> */
    use HasFactory;

    /**
     * Readable number prefix per document type.
     *
     * @var array<string, string>
     */
    public const PREFIXES = [
        'offer' => 'OFR',
        'order' => 'ORD',
        'delivery' => 'DLV',
        'price_agreement' => 'PA',
        'client_invoice' => 'INV',
        'supplier_invoice' => 'SINV',
        'purchase_order' => 'PO',
        'goods_receipt' => 'GR',
        'service_ticket' => 'SRV',
        'payment' => 'PAY',
        'refund' => 'RFD',
        'sales_contract' => 'SC',
        // S12b: not "INV" (the payment matcher reads INV- numbers from payment purposes).
        'investment_agreement' => 'IA',
        'investment_payout' => 'IPY',
    ];

    /**
     * Issue the next readable number for a document type, e.g. "ORD-2026-000123".
     * Numbering restarts every year. The row lock lasts until the caller's transaction commits, so callers take
     * the number as late as possible (OfferWorkflow::create() prices the lines first).
     */
    public static function next(string $documentType, ?CarbonInterface $date = null): string
    {
        $period = ($date ?? now())->year;

        return sprintf('%s-%d-%06d', self::prefixFor($documentType), $period, self::nextValue($documentType, $date));
    }

    /**
     * Issue the next plain number of a type for the year of $date (default today): 1, 2, 3, … restarting every year.
     */
    public static function nextValue(string $documentType, ?CarbonInterface $date = null): int
    {
        $prefix = self::prefixFor($documentType);
        $period = ($date ?? now())->year;

        return DB::transaction(function () use ($documentType, $prefix, $period): int {
            $sequence = self::lockedRow($documentType, $period);

            if ($sequence === null) {
                // First number of the year and the row wasn't pre-created (documents:prepare-sequences):
                // INSERT … IGNORE, so a concurrent first create never hits the unique (document_type, period) key,
                // and no locking read on the missing row (a gap lock two creators could deadlock on).
                self::insertRow($documentType, $prefix, $period);
                // A locking read sees the latest committed row (ours, or a concurrent creator's), unlike a snapshot read.
                $sequence = self::query()->where('document_type', $documentType)->where('period', $period)->lockForUpdate()->firstOrFail();
            }

            $sequence->increment('last_number');

            return (int) $sequence->last_number;
        });
    }

    /**
     * Create the counter rows of a year ahead of time (idempotent); scheduled in December for the next year.
     *
     * @return int the number of rows created
     */
    public static function preparePeriod(int $period): int
    {
        $created = 0;

        foreach (array_keys(self::PREFIXES) as $documentType) {
            $created += self::insertRow($documentType, self::prefixFor($documentType), $period);
        }

        return $created;
    }

    /**
     * Make sure one type's counter row of a year exists (idempotent).
     */
    public static function ensurePeriod(string $documentType, int $period): void
    {
        self::insertRow($documentType, self::prefixFor($documentType), $period);
    }

    private static function prefixFor(string $documentType): string
    {
        return self::PREFIXES[$documentType] ?? throw new InvalidArgumentException("Unknown document type [{$documentType}].");
    }

    /**
     * The year's row, locked, or null when it doesn't exist yet. Checked with a plain read first so a missing row is
     * never locked (no gap lock).
     */
    private static function lockedRow(string $documentType, int $period): ?self
    {
        $exists = self::query()->where('document_type', $documentType)->where('period', $period)->exists();

        return $exists
            ? self::query()->where('document_type', $documentType)->where('period', $period)->lockForUpdate()->first()
            : null;
    }

    private static function insertRow(string $documentType, string $prefix, int $period): int
    {
        $now = now();

        return self::query()->insertOrIgnore([
            'document_type' => $documentType,
            'period' => $period,
            'prefix' => $prefix,
            'last_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
