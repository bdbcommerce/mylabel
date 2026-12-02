<?php

namespace Database\Factories;

use App\Enums\KpiCause;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Models\KpiEntry;
use App\Models\KpiSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Ledger rows are written by App\Services\Kpi\KpiEvaluator; this factory is for model-level tests only (the append-only
 * and closed-month guards).
 *
 * @extends Factory<KpiEntry>
 */
class KpiEntryFactory extends Factory
{
    /**
     * Define the model's default state: the first plus of an order source, this month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $amount = fake()->numberBetween(1, 50) * 1_120_000;

        return [
            'kpi_source_id' => KpiSource::factory(),
            'kpi_code' => fn (array $attributes) => KpiSource::find($attributes['kpi_source_id'])->kpi_code,
            'source_type' => fn (array $attributes) => KpiSource::find($attributes['kpi_source_id'])->source_type,
            'source_id' => fn (array $attributes) => KpiSource::find($attributes['kpi_source_id'])->source_id,
            'company_id' => fn (array $attributes) => KpiSource::find($attributes['kpi_source_id'])->company_id,
            'seq' => 1,
            'streak' => 1,
            'amount' => $amount,
            'amount_net' => $amount / 1.12,
            'kind' => KpiEntryKind::FullyPaid,
            'period' => now()->format('Y-m'),
            'reason' => KpiPeriodReason::BankDate,
            'cause' => KpiCause::OrderPaid,
            'event_at' => now(),
            'bank_date' => today(),
        ];
    }
}
