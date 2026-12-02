<?php

namespace Database\Factories;

use App\Models\KpiExportLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiExportLog>
 */
class KpiExportLogFactory extends Factory
{
    /**
     * Define the model's default state: last month's summary downloaded as CSV.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'period' => now()->subMonth()->format('Y-m'),
            'file' => 'summary',
            'format' => 'csv',
            'user_id' => User::factory(),
        ];
    }
}
