<?php

namespace Database\Seeders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EDocumentStatus;
use App\Enums\StatusChangeSource;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\EDocument;
use App\Services\Documents\StatusRecorder;
use App\Services\EDocuments\NumberKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;

/**
 * Demo e-documents (S13b, local only, after SampleDataSeeder): e-fakturas and waybills of completed deliveries that 1C
 * already has (signed, waiting, one rejected and re-sent, one past the 60 days), an e-act of a service invoice, and
 * three for the Unmatched list (known STIR / unknown number, unknown STIR, a cancelled one). Each gets its creation
 * history row; linked ones a "matched" row on both sides.
 */
class EDocumentSeeder extends Seeder
{
    /** The marker row this seeder always writes last (an unknown buyer): present = already seeded. */
    public const MARKER_BUYER = '"NOMAʼLUM XARIDOR" MChJ';

    public function run(): void
    {
        // A re-run of db:seed is a no-op here (QA 2026-11-29: each run added documents and history rows).
        if (EDocument::query()->where('buyer_name', self::MARKER_BUYER)->exists()) {
            return;
        }

        $history = app(StatusRecorder::class);
        $deliveries = Delivery::query()->with('company')->whereNotNull('external_1c_number')->latest('delivered_at')->limit(10)->get();

        foreach ($deliveries as $index => $delivery) {
            $sent = ['sent_at' => ($delivery->delivered_at ?? now())->copy()->addHours(3), 'document_date' => ($delivery->delivered_at ?? now())->toDateString()];
            $document = match ($index % 5) {
                0, 1 => EDocument::factory()->linkedTo($delivery)->signed()->create($sent),
                2 => EDocument::factory()->linkedTo($delivery)->rejected('Narx shartnomadagidan farq qiladi')->create($sent),
                // Sent 65 days ago and never answered: polling stopped.
                3 => EDocument::factory()->linkedTo($delivery)->trackingStopped()->create(),
                default => EDocument::factory()->linkedTo($delivery)->create($sent),
            };
            $this->seedHistory($history, $document, $delivery);

            if ($index === 2) {
                // Re-sent after the rejection: the new one decides the badge again.
                $resent = EDocument::factory()->linkedTo($delivery)->create(['number' => $delivery->external_1c_number.'/1', 'sent_at' => now()->subHours(5)]);
                $this->seedHistory($history, $resent, $delivery);
            }

            if ($index < 4) {
                $waybill = EDocument::factory()->ttn()->linkedTo($delivery);
                $waybill = $index % 2 === 0 ? $waybill->signed() : $waybill;
                $this->seedHistory($history, $waybill->create(['sent_at' => ($delivery->delivered_at ?? now())->copy()->addHour()]), $delivery);
            }
        }

        $serviceInvoice = ClientInvoice::query()->with('company')->whereNull('delivery_id')->whereNotNull('external_1c_number')->first();

        if ($serviceInvoice !== null) {
            $this->seedHistory($history, EDocument::factory()->act()->signed()->linkedTo($serviceInvoice)->create(), $serviceInvoice);
        }

        $knownClient = Company::query()->whereNotNull('tax_id')->where('is_client', true)->first();

        if ($knownClient !== null) {
            $this->seedHistory($history, EDocument::factory()->create(['buyer_tax_id' => $knownClient->tax_id, 'buyer_name' => $knownClient->legal_name, 'company_id' => $knownClient->id, 'number' => 'РТ-009901', 'number_key' => NumberKey::from('РТ-009901')]));
        }

        $this->seedHistory($history, EDocument::factory()->create(['buyer_tax_id' => '309999001', 'buyer_name' => self::MARKER_BUYER]));
        $this->seedHistory($history, EDocument::factory()->cancelled()->create());
    }

    private function seedHistory(StatusRecorder $history, EDocument $document, ?Model $host = null): void
    {
        $history->record($document, null, EDocumentStatus::Waiting, null, source: StatusChangeSource::System, meta: ['operator' => $document->operator]);

        if ($document->status !== EDocumentStatus::Waiting) {
            $history->record($document, EDocumentStatus::Waiting, $document->status, null, source: StatusChangeSource::System, meta: ['operator' => $document->operator, 'operator_status' => $document->operator_status]);
        }

        if ($host !== null) {
            $history->event($document, $document->status, DocumentHistoryEvent::EDocumentMatched, null, meta: ['host' => $host->number, 'host_type' => $host->getMorphClass()]);
            $history->event($host, $host->status, DocumentHistoryEvent::EDocumentMatched, null, meta: ['e_document' => $document->number, 'type' => $document->type->value]);
        }
    }
}
