<?php

namespace Database\Factories;

use App\Enums\ServiceBilling;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Equipment;
use App\Models\ServiceTicket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceTicket>
 */
class ServiceTicketFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('service_ticket'),
            'status' => ServiceTicketStatus::New,
            'type' => ServiceTicketType::Repair,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'equipment_id' => fn (array $attributes): int => Equipment::factory()->soldTo(Company::find($attributes['company_id']))->create()->id,
            'billing' => ServiceBilling::Paid,
            'reported_fault' => fake()->randomElement(['Qogʻozni tortmayapti', 'Chop etishda chiziq qoldiradi', 'Xato kodi C7990', 'Yoqilmayapti']),
            'currency' => 'UZS',
        ];
    }

    public function status(ServiceTicketStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function diagnosing(): static
    {
        return $this->status(ServiceTicketStatus::Diagnosing);
    }

    public function awaitingApproval(): static
    {
        return $this->status(ServiceTicketStatus::AwaitingApproval);
    }

    public function awaitingParts(): static
    {
        return $this->status(ServiceTicketStatus::AwaitingParts);
    }

    public function inProgress(): static
    {
        return $this->status(ServiceTicketStatus::InProgress);
    }

    public function ready(): static
    {
        return $this->status(ServiceTicketStatus::Ready);
    }

    public function closed(): static
    {
        return $this->status(ServiceTicketStatus::Closed);
    }

    public function cancelled(): static
    {
        return $this->status(ServiceTicketStatus::Cancelled);
    }

    public function onSite(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => ServiceTicketType::OnSite,
            'equipment_id' => null,
            'scheduled_at' => now()->addDays(2),
        ]);
    }

    /**
     * Pre-sale testing of one of our own in-stock units (no client yet).
     */
    public function preSale(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => ServiceTicketType::PreSale,
            'company_id' => null,
            'manager_id' => null,
            'equipment_id' => Equipment::factory()->refurbished(),
            'billing' => ServiceBilling::Internal,
            'reported_fault' => null,
        ]);
    }

    public function underWarranty(): static
    {
        return $this->state(fn (array $attributes): array => ['billing' => ServiceBilling::Warranty]);
    }
}
