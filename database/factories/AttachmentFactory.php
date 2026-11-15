<?php

namespace Database\Factories;

use App\Enums\AttachmentKind;
use App\Models\Attachment;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<Attachment>
 */
class AttachmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'attachable_type' => (new Order)->getMorphClass(),
            'attachable_id' => fn (): string => Order::factory()->create()->id,
            'disk' => 'local',
            'path' => 'attachments/'.fake()->uuid().'.jpg',
            'original_name' => fake()->word().'.jpg',
            'mime' => 'image/jpeg',
            'size' => fake()->numberBetween(50_000, 2_000_000),
            'kind' => AttachmentKind::Other,
        ];
    }

    public function attachedTo(Model $attachable): static
    {
        return $this->state(fn (array $attributes): array => [
            'attachable_type' => $attachable->getMorphClass(),
            'attachable_id' => (string) $attachable->getKey(),
        ]);
    }
}
