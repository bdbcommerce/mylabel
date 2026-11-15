<?php

namespace Database\Factories;

use App\Models\ClientInvoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<PaymentAllocation>
 */
class PaymentAllocationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory()->confirmed(),
            'allocatable_type' => (new ClientInvoice)->getMorphClass(),
            'allocatable_id' => fn (array $attributes): string => ClientInvoice::factory()->issued()->create([
                'company_id' => Payment::find($attributes['payment_id'])->company_id,
            ])->id,
            'amount' => fn (array $attributes): float => (float) Payment::find($attributes['payment_id'])->amount,
        ];
    }

    /**
     * Allocate to a specific client or supplier invoice.
     */
    public function toInvoice(Model $invoice): static
    {
        return $this->state(fn (array $attributes): array => [
            'allocatable_type' => $invoice->getMorphClass(),
            'allocatable_id' => $invoice->getKey(),
        ]);
    }
}
