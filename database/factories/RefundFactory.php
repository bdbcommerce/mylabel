<?php

namespace Database\Factories;

use App\Enums\RefundReason;
use App\Enums\RefundStatus;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\DocumentSequence;
use App\Models\Refund;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Refund>
 */
class RefundFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('refund'),
            'status' => RefundStatus::Requested,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'amount' => fake()->numberBetween(1, 20) * 100_000,
            'currency' => 'UZS',
            'reason_code' => RefundReason::Overpayment,
            'company_bank_account_id' => fn (array $attributes): int => CompanyBankAccount::factory()->create(['company_id' => $attributes['company_id']])->id,
            'bank_account_snapshot' => fn (array $attributes): array => self::snapshot(CompanyBankAccount::with('company')->find($attributes['company_bank_account_id'])),
        ];
    }

    /**
     * The snapshot a refund keeps of the client bank account it pays to (S11 D5).
     *
     * @return array{bank_name: ?string, mfo: ?string, swift: ?string, account_number: ?string, holder: ?string}
     */
    public static function snapshot(?CompanyBankAccount $account): array
    {
        return [
            'bank_name' => $account?->bank_name,
            'mfo' => $account?->mfo,
            'swift' => $account?->swift,
            'account_number' => $account?->account_number,
            'holder' => $account?->company?->legal_name,
        ];
    }

    public function paid(?float $paidAmount = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => RefundStatus::Paid,
            'paid_amount' => $paidAmount ?? $attributes['amount'],
            'paid_at' => now(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => RefundStatus::Cancelled, 'cancelled_at' => now()]);
    }
}
