<?php

namespace Database\Factories;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->randomElement(['Mijozga qoʻngʻiroq qilish', 'Taklifni yuborish', 'Toʻlovni tekshirish', 'Yetkazib berishni tasdiqlash']),
            'description' => null,
            'assignee_id' => User::factory(),
            'author_id' => null,
            'due_at' => now()->addDays(fake()->numberBetween(1, 7)),
            'status' => TaskStatus::Open,
        ];
    }

    public function status(TaskStatus $status): static
    {
        return $this->state(fn (array $attributes): array => ['status' => $status]);
    }

    public function inProgress(): static
    {
        return $this->status(TaskStatus::InProgress);
    }

    public function done(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TaskStatus::Done,
            'completed_at' => now(),
            'completed_by' => fn (array $resolved): ?int => $resolved['assignee_id'],
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => TaskStatus::Cancelled, 'cancel_reason' => 'Endi kerak emas.']);
    }

    public function overdue(): static
    {
        return $this->state(fn (array $attributes): array => ['due_at' => now()->subHours(2)]);
    }

    public function about(Model $taskable): static
    {
        return $this->state(fn (array $attributes): array => [
            'taskable_type' => $taskable->getMorphClass(),
            'taskable_id' => (string) $taskable->getKey(),
        ]);
    }
}
