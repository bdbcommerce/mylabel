<?php

namespace Database\Factories;

use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceFile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SupplierInvoiceFile>
 */
class SupplierInvoiceFileFactory extends Factory
{
    /**
     * Define the model's default state: a JPEG photo posted in the intake group.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_invoice_id' => SupplierInvoice::factory(),
            'page_no' => 1,
            'telegram_chat_id' => -1002000000001,
            'telegram_message_id' => fake()->unique()->numberBetween(100, 999_999),
            'telegram_file_id' => 'AgACAgIAAxkBAA'.Str::random(40),
            'telegram_file_unique_id' => 'AQAD'.Str::random(12),
            'mime' => 'image/jpeg',
            'size' => fake()->numberBetween(80_000, 900_000),
            'original_name' => null,
        ];
    }

    public function pdf(): static
    {
        return $this->state(fn (array $attributes): array => [
            'telegram_file_id' => 'BQACAgIAAxkBAA'.Str::random(40),
            'mime' => 'application/pdf',
            'original_name' => 'hisob-faktura.pdf',
        ]);
    }
}
