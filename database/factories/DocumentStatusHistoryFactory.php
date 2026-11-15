<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Enums\StatusChangeSource;
use App\Models\DocumentStatusHistory;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<DocumentStatusHistory>
 */
class DocumentStatusHistoryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'documentable_type' => (new Order)->getMorphClass(),
            'documentable_id' => fn (): string => Order::factory()->create()->id,
            'from_status' => null,
            'to_status' => OrderStatus::New->value,
            'source' => StatusChangeSource::User,
            'created_at' => now(),
        ];
    }

    /**
     * Record a change on a specific document.
     */
    public function forDocument(Model $document): static
    {
        return $this->state(fn (array $attributes): array => [
            'documentable_type' => $document->getMorphClass(),
            'documentable_id' => (string) $document->getKey(),
        ]);
    }
}
