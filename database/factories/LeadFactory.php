<?php

namespace Database\Factories;

use App\Enums\LeadKind;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->randomElement(['Aziz', 'Dilshod', 'Jasur', 'Sardor', 'Bekzod', 'Otabek', 'Rustam', 'Nodira', 'Gulnora', 'Malika', 'Shahlo', 'Feruza']).' '.fake()->randomElement(['Karimov', 'Yusupov', 'Abdullayev', 'Xolmatov', 'Saidov', 'Rahimov', 'Tursunov', 'Ismoilov']),
            'company_name' => fake()->randomElement(['Olmazor Savdo', 'Bektemir Sanoat', 'Uchtepa Agro', null]),
            'contact_phone' => '998'.fake()->randomElement(['90', '91', '93', '94', '97', '98', '99', '33', '88']).fake()->numerify('#######'),
            'contact_email' => fake()->safeEmail(),
            'source' => fake()->randomElement(LeadSource::cases()),
            'status' => LeadStatus::New,
        ];
    }

    public function status(LeadStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function inProgress(): static
    {
        return $this->status(LeadStatus::InProgress);
    }

    public function converted(): static
    {
        return $this->status(LeadStatus::Converted);
    }

    public function lost(): static
    {
        return $this->status(LeadStatus::Lost);
    }

    /**
     * A shop form lead (S5): source website, unassigned, the visitor's answers in details.
     *
     * @param  array<string, string>  $details
     */
    public function fromWebsiteForm(LeadKind $kind = LeadKind::Callback, array $details = []): static
    {
        return $this->state(fn (array $attributes): array => [
            'source' => LeadSource::Site,
            'kind' => $kind,
            'manager_id' => null,
            'contact_email' => null,
            'details' => $details !== [] ? $details : match ($kind) {
                LeadKind::OfferRequest => ['need' => '3 ta Zebra ZD421t va 100 rulon 58×40 etiketka', 'language' => 'uz'],
                LeadKind::CustomLabel => ['roll_width' => '61', 'label_width' => '58', 'label_height' => '40', 'columns' => '1', 'material' => 'thermal', 'quantity' => '10 000', 'language' => 'uz'],
                LeadKind::Repair => ['device_model' => 'Zebra ZD421t', 'serial' => 'D4J21234', 'fault' => 'Etiketka xira chiqadi', 'language' => 'uz'],
                LeadKind::Callback => ['comment' => 'Skaner tanlashda yordam kerak', 'language' => 'uz'],
            },
        ]);
    }
}
