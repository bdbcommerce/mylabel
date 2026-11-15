<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PartnerFeed;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PartnerFeed>
 */
class PartnerFeedFactory extends Factory
{
    /**
     * Define the model's default state: a partner with no token and no generated file yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
        ];
    }
}
