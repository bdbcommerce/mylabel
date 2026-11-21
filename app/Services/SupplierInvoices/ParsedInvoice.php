<?php

namespace App\Services\SupplierInvoices;

/**
 * What the reader got from an invoice file, already checked against InvoiceParser::schema() (types, lengths, ranges).
 * Values are as printed: nothing is matched to our data yet (ParsedInvoiceMapper does that).
 *
 * @phpstan-type Line array{text: ?string, sku: ?string, barcode: ?string, qty: ?float, unit: ?string, unit_price: ?float, line_total: ?float, vat_rate: ?float, vat_amount: ?float, kind: string}
 */
final readonly class ParsedInvoice
{
    /**
     * @param  array{name: ?string, tax_id: ?string, bank_account: ?string, bank_mfo: ?string}  $supplier
     * @param  array{number: ?string, date: ?string, currency: ?string, total: ?float, vat_total: ?float, purchase_order_reference: ?string}  $invoice
     * @param  list<Line>  $lines
     * @param  list<string>  $unsure  field paths the reader wasn't sure of ("invoice.number", "lines.2.qty")
     */
    public function __construct(
        public bool $isInvoice,
        public array $supplier,
        public array $invoice,
        public array $lines,
        public array $unsure,
        public string $model,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'is_invoice' => $this->isInvoice,
            'supplier' => $this->supplier,
            'invoice' => $this->invoice,
            'lines' => $this->lines,
            'unsure' => $this->unsure,
        ];
    }
}
