<?php

namespace App\Services\SupplierInvoices;

use App\Models\Company;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\Quantity;
use App\Services\Documents\SupplierInvoiceMatcher;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Turns a ParsedInvoice into SupplierInvoiceWorkflow input (header + lines) and our own confidence:
 *
 *  - the supplier is found by STIR only (one supplier company with that tax id, else none: "supplier not identified");
 *  - values are cleaned so they always pass the workflow's validation (whole UZS, dates, units); a line that can't be
 *    stored (no text, no qty, no amount, a fraction of a piece) is left out and listed as unsure (the totals check
 *    then shows the gap);
 *  - confidence = the share of our checks that passed (never the model's own rating): number, date, STIR, supplier
 *    known, lines, total, Σ lines = total, VAT total, bank account, qty × price = amount and VAT per line, no line left out.
 */
class ParsedInvoiceMapper
{
    /**
     * @return array{header: array<string, mixed>, lines: list<array<string, mixed>>, payload: array<string, mixed>, confidence: float, purchase_order: ?string}
     */
    public function map(ParsedInvoice $parsed): array
    {
        $unsure = $parsed->unsure;
        $taxId = self::digits($parsed->supplier['tax_id'], 14);
        $company = $this->supplierFor($taxId);
        [$date, $dateOk] = self::date($parsed->invoice['date']);
        $currency = self::currency($parsed->invoice['currency']);
        $total = self::whole($parsed->invoice['total']);
        $account = self::digits($parsed->supplier['bank_account'], 34);

        if ($parsed->invoice['date'] !== null && ! $dateOk) {
            $unsure[] = 'invoice.date';
        }

        $lines = [];
        $dropped = [];
        $checks = [
            'number' => $parsed->invoice['number'] !== null,
            'date' => $date !== null,
            'tax_id' => $taxId !== null && in_array(strlen($taxId), [9, 14], true),
            'supplier_known' => $company !== null,
            'lines' => $parsed->lines !== [],
            'total' => $total !== null,
            'bank_account' => $account !== null && strlen($account) === 20,
        ];

        foreach ($parsed->lines as $index => $line) {
            $no = $index + 1;
            $mapped = $this->line($line);

            if ($mapped === null) {
                $dropped[] = $no;
                $unsure[] = "lines.{$no}";

                continue;
            }

            if ($line['unit_price'] !== null && $line['qty'] !== null) {
                $checks["lines.{$no}.amount"] = abs($line['qty'] * $line['unit_price'] - $mapped['line_total']) <= max(1.0, $line['qty'] * 0.01 + 1);
            }

            if ($mapped['vat_amount'] !== null && $mapped['vat_rate'] !== null) {
                $checks["lines.{$no}.vat"] = abs(SupplierInvoiceMatcher::vatOf($mapped['line_total'], $mapped['vat_rate']) - $mapped['vat_amount']) <= 1;
            }

            $lines[] = $mapped;
        }

        if ($total !== null && $lines !== []) {
            $checks['lines_total'] = abs(array_sum(array_column($lines, 'line_total')) - $total) <= count($lines);
        }

        if (($vatTotal = self::whole($parsed->invoice['vat_total'])) !== null && $lines !== []) {
            $checks['vat_total'] = abs(array_sum(array_map(
                fn (array $line): float => $line['vat_amount'] ?? SupplierInvoiceMatcher::vatOf($line['line_total'], (float) ($line['vat_rate'] ?? 12)),
                $lines,
            )) - $vatTotal) <= count($lines);
        }

        $checks['no_line_left_out'] = $dropped === [];
        $passed = count(array_filter($checks));

        return [
            'header' => [
                'company_id' => $company?->id,
                'supplier_number' => $parsed->invoice['number'],
                'supplier_date' => $date,
                'supplier_name_read' => $parsed->supplier['name'],
                'supplier_tax_id' => $taxId,
                'supplier_bank_account' => $account,
                'supplier_bank_mfo' => self::digits($parsed->supplier['bank_mfo'], 11),
                'declared_total' => $total === null ? null : (string) (int) $total,
                'currency' => $currency,
            ],
            'lines' => $lines,
            'payload' => [
                'model' => $parsed->model,
                'read' => $parsed->toArray(),
                'unsure' => array_values(array_unique($unsure)),
                'left_out_lines' => $dropped,
                'checks' => $checks,
            ],
            'confidence' => $checks === [] ? 0.0 : round($passed / count($checks) * 100, 2),
            'purchase_order' => self::purchaseOrderNumber($parsed->invoice['purchase_order_reference']),
        ];
    }

    /**
     * A PO number (PO-2026-000123) in free text: a caption, or the document's reference.
     */
    public static function purchaseOrderNumber(?string $text): ?string
    {
        return preg_match('/\bPO-(\d{4})-(\d{1,6})\b/i', (string) $text, $match) === 1
            ? sprintf('PO-%s-%06d', $match[1], (int) $match[2])
            : null;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>|null
     */
    private function line(array $line): ?array
    {
        $text = $line['text'];
        $qty = $line['qty'];
        $unit = $line['unit'] === null ? null : mb_strtolower($line['unit']);
        $amount = $line['line_total'] ?? ($qty !== null && $line['unit_price'] !== null ? $qty * $line['unit_price'] : null);

        if ($text === null || $qty === null || $qty <= 0 || $amount === null || $amount < 0) {
            return null;
        }

        $qty = round($qty, 3);

        // No unit printed: the workflow falls back to the PO line's / product's unit or pieces, so a fraction can't pass.
        if (! Quantity::fitsUnit($qty, $unit ?? 'pcs')) {
            return null;
        }

        $rate = $line['vat_rate'] !== null && $line['vat_rate'] >= 0 && $line['vat_rate'] <= 100 ? round($line['vat_rate'], 2) : null;
        $vat = self::whole($line['vat_amount']);

        return [
            'line_type' => $line['kind'] === 'goods' ? 'goods' : 'expense',
            'sku' => $line['sku'] ?? $line['barcode'],
            'name' => mb_substr($text, 0, 255),
            'raw_description' => $text,
            'unit' => $unit,
            'qty' => $qty,
            'line_total' => DocumentTotals::wholeSum($amount),
            'vat_rate' => $rate,
            'vat_amount' => $vat,
        ];
    }

    /**
     * Supplier by STIR only (review §5): exactly one supplier company with that tax id.
     */
    private function supplierFor(?string $taxId): ?Company
    {
        if ($taxId === null || ! in_array(strlen($taxId), [9, 14], true)) {
            return null;
        }

        $found = Company::query()->where('tax_id', $taxId)->where('is_supplier', true)->limit(2)->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * @return array{0: ?string, 1: bool} the date as Y-m-d (null when missing / impossible) and whether it was valid
     */
    private static function date(?string $value): array
    {
        if ($value === null) {
            return [null, false];
        }

        foreach (['Y-m-d', 'd.m.Y'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }

            if ($date !== null && $date->format($format) === $value && $date->year >= 2000 && $date->lte(now()->addYear())) {
                return [$date->format('Y-m-d'), true];
            }
        }

        return [null, false];
    }

    /**
     * ISO code; so'm / сум → UZS; an unknown symbol → XXX (stored, never approvable: foreign currency, U8).
     */
    private static function currency(?string $value): string
    {
        $code = mb_strtoupper(trim((string) $value));
        $code = str_replace(['ʻ', '’', "'", '`', '.'], '', $code);

        return match (true) {
            $code === '' => 'UZS',
            in_array($code, ['UZS', 'SOM', 'SUM', 'СУМ', 'СЎМ', 'UZ SOM', 'СУМ УЗБ'], true) => 'UZS',
            in_array($code, ['$', 'USD', 'ДОЛЛ'], true) => 'USD',
            in_array($code, ['€', 'EUR', 'ЕВРО'], true) => 'EUR',
            in_array($code, ['₽', 'RUB', 'РУБ'], true) => 'RUB',
            preg_match('/^[A-Z]{3}$/', $code) === 1 => $code,
            default => 'XXX',
        };
    }

    private static function whole(?float $value): ?float
    {
        return $value === null || $value < 0 ? null : DocumentTotals::wholeSum($value);
    }

    private static function digits(?string $value, int $max): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits === '' ? null : substr($digits, 0, $max);
    }
}
