<?php

namespace Database\Factories;

use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Offer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Offer>
 */
class OfferFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): string => DocumentSequence::next('offer'),
            'status' => OfferStatus::Draft,
            'company_id' => Company::factory(),
            'manager_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->manager_id,
            'price_type_id' => fn (array $attributes): ?int => Company::find($attributes['company_id'])?->price_type_id,
            'language' => 'uz',
            'source' => OfferSource::Crm,
            'valid_until' => now()->addDays(14),
            'currency' => 'UZS',
        ];
    }

    public function status(OfferStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function sent(): static
    {
        return $this->status(OfferStatus::Sent);
    }

    public function accepted(): static
    {
        return $this->status(OfferStatus::Accepted);
    }

    public function rejected(): static
    {
        return $this->status(OfferStatus::Rejected);
    }

    public function expired(): static
    {
        return $this->status(OfferStatus::Expired);
    }

    /**
     * A customer link that opens once the offer is sent.
     */
    public function withPublicLink(): static
    {
        return $this->state(fn (array $attributes): array => ['public_code' => Str::random(16), 'is_public' => true]);
    }

    public function fromStorefront(): static
    {
        return $this->state(fn (array $attributes): array => ['source' => OfferSource::Website, 'status' => OfferStatus::Sent]);
    }
}
