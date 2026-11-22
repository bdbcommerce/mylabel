<?php

namespace Database\Factories;

use App\Enums\EDocumentLinkSource;
use App\Enums\EDocumentStatus;
use App\Enums\EDocumentSubtype;
use App\Enums\EDocumentType;
use App\Models\EDocument;
use App\Services\EDocuments\EDocumentCurrent;
use App\Services\EDocuments\NumberKey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<EDocument>
 */
class EDocumentFactory extends Factory
{
    /**
     * Define the model's default state: an unmatched e-faktura from Didox, waiting for the client.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = 'РТ-'.fake()->unique()->numerify('000###');
        $operatorId = fake()->unique()->uuid();

        // operator_refs always repeats the row's own operator id (EDocumentImporter keeps it so).
        $sentAt = now()->subDays(fake()->numberBetween(1, 20))->setTime(fake()->numberBetween(9, 18), fake()->numberBetween(0, 59));

        return [
            'operator' => 'didox',
            'operator_document_id' => $operatorId,
            'operator_refs' => fn (array $attributes): array => [
                $attributes['operator'] => $attributes['operator_document_id'],
            ],
            'roaming_id' => fake()->unique()->regexify('[0-9A-F]{24}'),
            'type' => EDocumentType::Faktura,
            'subtype' => EDocumentSubtype::Original,
            'number' => $number,
            'number_key' => NumberKey::from($number),
            'document_date' => $sentAt->toDateString(),
            'buyer_tax_id' => fake()->numerify('3########'),
            'buyer_name' => '"'.mb_strtoupper(fake()->lastName()).' SAVDO" MChJ',
            'total' => fake()->numberBetween(5, 80) * 100_000,
            'status' => EDocumentStatus::Waiting,
            'operator_status' => '1',
            'sent_at' => $sentAt,
            'action_date_only' => false,
            'is_current' => false,
        ];
    }

    public function signed(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => EDocumentStatus::Signed, 'operator_status' => '3', 'signed_at' => now()->subDay()->setTime(14, 30)]);
    }

    public function rejected(string $reason = 'Summa shartnomaga mos emas'): static
    {
        return $this->state(fn (array $attributes): array => ['status' => EDocumentStatus::Rejected, 'operator_status' => '4', 'rejected_at' => now()->subDay()->setTime(11, 5), 'rejection_reason' => $reason]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => EDocumentStatus::Cancelled, 'operator_status' => '6', 'cancelled_at' => now()->subHours(3)]);
    }

    public function ttn(): static
    {
        return $this->state(fn (array $attributes): array => ['type' => EDocumentType::Ttn]);
    }

    public function act(): static
    {
        return $this->state(fn (array $attributes): array => ['type' => EDocumentType::Act]);
    }

    public function trackingStopped(): static
    {
        return $this->state(fn (array $attributes): array => ['sent_at' => now()->subDays(65), 'document_date' => now()->subDays(65)->toDateString(), 'tracking_stopped_at' => now()->subDays(5)]);
    }

    /**
     * Linked to a delivery or client invoice (number = its 1C number, buyer = its client's STIR), badge refreshed.
     */
    public function linkedTo(Model $host, EDocumentLinkSource $source = EDocumentLinkSource::Auto): static
    {
        $host->loadMissing('company');
        $number = $host->getAttribute('external_1c_number') ?? 'РТ-'.fake()->unique()->numerify('000###');

        return $this->state(fn (array $attributes): array => [
            'number' => $number,
            'number_key' => NumberKey::from($number),
            'buyer_tax_id' => $host->company?->tax_id ?? $attributes['buyer_tax_id'],
            'buyer_name' => $host->company?->legal_name ?? $attributes['buyer_name'],
            'company_id' => $host->getAttribute('company_id'),
            'linkable_type' => $host->getMorphClass(),
            'linkable_id' => $host->getKey(),
            'link_source' => $source,
            'linked_at' => now(),
        ])->afterCreating(fn (EDocument $document) => EDocumentCurrent::refresh($document->linkable_type, $document->linkable_id));
    }
}
