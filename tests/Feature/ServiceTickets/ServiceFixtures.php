<?php

namespace Tests\Feature\ServiceTickets;

use App\Enums\EquipmentStatus;
use App\Models\Equipment;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ServiceTicket;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\User;
use App\Services\ServiceTickets\ServiceSettings;
use App\Services\ServiceTickets\ServiceTicketWorkflow;
use Tests\Feature\Orders\OrderFixtures;

/**
 * S14 on top of OrderFixtures: a technician, a second technician, a purchase manager, a printhead part (4 in stock), a
 * toner part with none, a labour and a diagnosis service, a serialized replacement printer in stock, the client's sold
 * printer unit (out of warranty) and one under warranty, and Settings → Xizmat (diagnosis product + fee texts).
 */
trait ServiceFixtures
{
    use OrderFixtures;

    protected User $technician;

    protected User $otherTechnician;

    protected User $purchaser;

    protected Product $printhead;

    protected Product $labour;

    protected Product $diagnosis;

    protected Equipment $oldUnit;

    protected Equipment $warrantyUnit;

    protected function setUpService(): void
    {
        $this->setUpOrders();

        $this->technician = User::factory()->create(['name' => 'Bekzod Toʻrayev'])->assignRole('technical-service');
        $this->otherTechnician = User::factory()->create(['name' => 'Sardor Texnik'])->assignRole('technical-service');
        $this->purchaser = User::factory()->create(['name' => 'Dilshod Xarid'])->assignRole('purchase-manager');

        $this->printhead = Product::factory()->sparePart()->create(['sku' => 'PH-ZD421', 'name' => 'Bosma kallagi ZD421', 'base_price' => 1_500_000, 'vat_rate' => 12, 'unit' => 'pcs']);
        $this->labour = Product::factory()->service()->create(['sku' => 'SRV-LABOUR', 'name' => 'Taʼmirlash ishi', 'base_price' => 250_000, 'vat_rate' => 12, 'unit' => 'hour']);
        $this->diagnosis = Product::factory()->service()->create(['sku' => 'SRV-DIAG', 'name' => 'Diagnostika', 'base_price' => 150_000, 'vat_rate' => 12]);

        foreach ([$this->printhead, $this->labour, $this->diagnosis] as $product) {
            ProductPrice::factory()->create(['product_id' => $product->id, 'price_type_id' => $this->priceType->id, 'price' => (float) $product->base_price]);
        }

        StockBalance::factory()->create(['product_id' => $this->printhead->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 4]);

        Setting::create(['key' => ServiceSettings::DIAGNOSIS_PRODUCT, 'value' => $this->diagnosis->id]);
        Setting::create(['key' => ServiceSettings::FEE_TEXT, 'value' => ['uz' => 'Diagnostika 150 000', 'ru' => 'Диагностика 150 000', 'en' => null]]);

        $this->oldUnit = Equipment::factory()->create([
            'product_id' => $this->printer->id, 'serial_number' => 'D4J213800721', 'company_id' => $this->annualClient->id,
            'status' => EquipmentStatus::Sold, 'sold_at' => now()->subYears(2), 'warranty_until' => now()->subYear(),
        ]);
        $this->warrantyUnit = Equipment::factory()->create([
            'product_id' => $this->printer->id, 'serial_number' => 'D4J213800999', 'company_id' => $this->annualClient->id,
            'status' => EquipmentStatus::Sold, 'sold_at' => now()->subMonth(), 'warranty_until' => now()->addMonths(11),
        ]);
    }

    protected function service(): ServiceTicketWorkflow
    {
        return app(ServiceTicketWorkflow::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function openRepair(?Equipment $unit = null, array $overrides = [], ?User $by = null): ServiceTicket
    {
        return $this->service()->open($by ?? $this->operator, $overrides + [
            'type' => 'repair',
            'company_id' => $this->annualClient->id,
            'contact_id' => $this->contact->id,
            'equipment_id' => ($unit ?? $this->oldUnit)->id,
            'reported_fault' => 'Etiketkada oq chiziqlar',
            'accessories' => 'Quvvat bloki',
        ]);
    }

    /**
     * A repair assigned to the technician and in diagnosis.
     */
    protected function diagnosing(?Equipment $unit = null): ServiceTicket
    {
        $ticket = $this->openRepair($unit);
        $this->service()->assign($ticket, $this->technician, $this->technician->id);

        return $this->service()->startDiagnosis($ticket->fresh(), $this->technician);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function partAndLabour(float $parts = 1, float $hours = 1): array
    {
        return [
            ['product_id' => $this->printhead->id, 'qty' => $parts],
            ['product_id' => $this->labour->id, 'qty' => $hours],
        ];
    }

    /**
     * A paid repair with a printhead + 1 h labour, approved by the client and in progress.
     */
    protected function approvedRepair(): ServiceTicket
    {
        $ticket = $this->diagnosing();
        $this->service()->saveWork($ticket, $this->technician, $this->partAndLabour(), 'Kallak kuygan', true);
        $this->service()->sendEstimate($ticket->fresh(), $this->technician);

        return $this->service()->clientApproved($ticket->fresh(), $this->operator, ['contact_id' => $this->contact->id, 'method' => 'phone']);
    }
}
