<?php

namespace Database\Factories;

use App\Models\DocumentSequence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentSequence>
 */
class DocumentSequenceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_type' => $type = fake()->randomElement(array_keys(DocumentSequence::PREFIXES)),
            'period' => now()->year,
            'prefix' => DocumentSequence::PREFIXES[$type],
            'last_number' => 0,
        ];
    }
}
