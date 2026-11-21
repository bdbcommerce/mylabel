<?php

namespace Database\Factories;

use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\SupplierInvoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupplierInvoice>
 */
class SupplierInvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('supplier_invoice'),
            'status' => SupplierInvoiceStatus::New,
            'company_id' => Company::factory()->supplier(),
            'supplier_number' => fake()->numerify('###'),
            'supplier_date' => now()->subDays(2),
            'source' => SupplierInvoiceSource::Manual,
            'currency' => 'UZS',
            'exchange_rate' => null,
            'due_date' => now()->addDays(10),
        ];
    }

    public function status(SupplierInvoiceStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function needsReview(): static
    {
        return $this->status(SupplierInvoiceStatus::NeedsReview);
    }

    public function matched(): static
    {
        return $this->status(SupplierInvoiceStatus::Matched);
    }

    public function approved(): static
    {
        return $this->status(SupplierInvoiceStatus::Approved);
    }

    public function partiallyPaid(): static
    {
        return $this->status(SupplierInvoiceStatus::PartiallyPaid);
    }

    public function paid(): static
    {
        return $this->status(SupplierInvoiceStatus::Paid);
    }

    public function rejected(): static
    {
        return $this->status(SupplierInvoiceStatus::Rejected);
    }

    /**
     * An unverified invoice read by OCR from a Telegram photo; the supplier isn't identified yet.
     */
    public function fromTelegramOcr(): static
    {
        return $this->state(fn (array $attributes): array => [
            'source' => SupplierInvoiceSource::TelegramOcr,
            'company_id' => null,
            'parse_state' => SupplierInvoiceParseState::Parsed,
            'parsed_at' => now(),
            'telegram_sender_id' => fake()->numberBetween(100_000_000, 999_999_999),
            'telegram_sender_name' => fake()->firstName(),
            'ocr_payload' => ['raw_text' => 'HISOB-FAKTURA № '.fake()->numerify('###')],
            'ocr_confidence' => fake()->randomFloat(2, 55, 99),
        ]);
    }

    /**
     * An invoice in a foreign currency, with its own rate to UZS on its own rate date.
     */
    public function inCurrency(string $currency, float $exchangeRate): static
    {
        return $this->state(fn (array $attributes): array => [
            'currency' => $currency, 'exchange_rate' => $exchangeRate, 'exchange_rate_date' => today(),
        ]);
    }
}
