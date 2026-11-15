<?php

namespace Tests\Feature\Documents;

use App\Services\Documents\DocumentTotals;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * VAT-inclusive whole-sum math (user, 2026-10-17): line_total = qty × price × (1 − discount),
 * vat_amount = line_total × rate / (100 + rate), both rounded half up to whole sum per line.
 */
class DocumentTotalsTest extends TestCase
{
    public function test_worked_example_rounds_each_line_to_whole_sum_and_sums_the_header(): void
    {
        $lines = [
            DocumentTotals::line(20, 1_190_000, 0, 12),
            DocumentTotals::line(2, 10_640_000, 5, 12),
            DocumentTotals::line(10, 139_000, 0, 12),
        ];

        $this->assertSame(['line_total' => 23_800_000.0, 'vat_amount' => 2_550_000.0], $lines[0]);
        $this->assertSame(['line_total' => 20_216_000.0, 'vat_amount' => 2_166_000.0], $lines[1]);
        // 1 390 000 × 12 / 112 = 148 928.57… → 148 929
        $this->assertSame(['line_total' => 1_390_000.0, 'vat_amount' => 148_929.0], $lines[2]);

        $this->assertSame(
            ['subtotal' => 40_541_071.0, 'vat_total' => 4_864_929.0, 'total' => 45_406_000.0],
            DocumentTotals::header($lines),
        );
    }

    /**
     * @return array<string, array{0: float|int|string, 1: float|int|string, 2: float|int|string, 3: float|int|string, 4: float, 5: float}>
     */
    public static function lines(): array
    {
        return [
            'half a sum rounds up' => [3, 333, 50, 12, 500.0, 54.0],
            'fractional qty' => ['1.5', 1_001, 0, 12, 1_502.0, 161.0],
            'zero VAT rate' => [4, 25_000, 0, 0, 100_000.0, 0.0],
            'full discount' => [5, 99_000, 100, 12, 0.0, 0.0],
            'decimal strings from the database' => ['2.000', '1190000.00', '0.00', '12.00', 2_380_000.0, 255_000.0],
        ];
    }

    #[DataProvider('lines')]
    public function test_line_amounts(float|int|string $qty, float|int|string $price, float|int|string $discount, float|int|string $rate, float $lineTotal, float $vat): void
    {
        $this->assertSame(['line_total' => $lineTotal, 'vat_amount' => $vat], DocumentTotals::line($qty, $price, $discount, $rate));
    }

    public function test_header_vat_is_the_sum_of_rounded_line_vat_not_recomputed_from_the_total(): void
    {
        $lines = [DocumentTotals::line(1, 5, 0, 12), DocumentTotals::line(1, 5, 0, 12)];

        // Each line holds 0.54 VAT → 1; recomputing from the 10 total would give 1, but per-line rounding gives 2.
        $this->assertSame(['subtotal' => 8.0, 'vat_total' => 2.0, 'total' => 10.0], DocumentTotals::header($lines));
    }

    public function test_whole_sum_rounds_half_away_from_zero(): void
    {
        $this->assertSame(1_191.0, DocumentTotals::wholeSum('1190.50'));
        $this->assertSame(1_190.0, DocumentTotals::wholeSum(1190.49));
    }

    /**
     * @return array<string, array{0: float|int|string, 1: float|int|string|null, 2: float}>
     */
    public static function netPrices(): array
    {
        return [
            '12%: 1 151 785.71… → 1 151 786' => [1_290_000, 12, 1_151_786.0],
            '12%: exactly half (1 400 / 112 = 12.5) rounds up' => [14, 12, 13.0],
            '12%: just under half rounds down' => [13, '12.00', 12.0],
            '15%' => [115, 15, 100.0],
            'rate 0: excl. = incl.' => [250_000, 0, 250_000.0],
            'no rate: excl. = incl.' => ['250000.00', null, 250_000.0],
        ];
    }

    #[DataProvider('netPrices')]
    public function test_net_unit_price_is_price_times_100_over_100_plus_rate_rounded_half_up(float|int|string $price, float|int|string|null $rate, float $expected): void
    {
        $this->assertSame($expected, DocumentTotals::netUnitPrice($price, $rate));
    }

    public function test_net_line_totals_add_up_to_the_header_subtotal(): void
    {
        $lines = [DocumentTotals::line(20, 1_190_000, 0, 12), DocumentTotals::line(2, 10_640_000, 5, 12), DocumentTotals::line(10, 139_000, 0, 12), DocumentTotals::line(3, 250_000, 0, 0)];

        $this->assertSame(1_241_071.0, DocumentTotals::netLineTotal(1_390_000, 148_929));
        $this->assertSame(750_000.0, DocumentTotals::netLineTotal($lines[3]['line_total'], $lines[3]['vat_amount']));
        $this->assertSame(
            DocumentTotals::header($lines)['subtotal'],
            array_sum(array_map(fn (array $line): float => DocumentTotals::netLineTotal($line['line_total'], $line['vat_amount']), $lines)),
        );
    }
}
