<?php

namespace Database\Factories;

use App\Enums\ClientInvoiceStatus;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an issued invoice (number taken, due in 14 days). draft() has no number, as a real draft (S11).
 *
 * @extends Factory<ClientInvoice>
 */
class ClientInvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (array $attributes): ?string => ($attributes['status'] ?? null) === ClientInvoiceStatus::Draft ? null : DocumentSequence::next('client_invoice'),
            'status' => ClientInvoiceStatus::Issued,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'currency' => 'UZS',
            'language' => 'uz',
            'issued_at' => fn (array $attributes): mixed => ($attributes['status'] ?? null) === ClientInvoiceStatus::Draft ? null : now(),
            'due_date' => today()->addDays(14)->toDateString(),
        ];
    }

    public function status(ClientInvoiceStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function draft(): static
    {
        return $this->status(ClientInvoiceStatus::Draft);
    }

    public function issued(): static
    {
        return $this->status(ClientInvoiceStatus::Issued);
    }

    public function partiallyPaid(): static
    {
        return $this->status(ClientInvoiceStatus::PartiallyPaid);
    }

    public function paid(): static
    {
        return $this->status(ClientInvoiceStatus::Paid);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ClientInvoiceStatus::Cancelled, 'cancelled_at' => now()]);
    }
}
