<?php

namespace Tests\Feature\PurchaseOrders;

use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Documents\PurchaseOrderWorkflow;
use Database\Seeders\RolePermissionSeeder;

/**
 * Staff of every role (one admin), the default warehouse, a domestic supplier with a 1C id, a foreign supplier with
 * none, a printer (pcs, VAT 12) and labels (roll) known to 1C, and a threshold of 10 000 000 sums. Call
 * setUpPurchaseOrders() from setUp() (after parent::setUp()).
 */
trait PurchaseOrderFixtures
{
    protected User $admin;

    protected User $purchaser;

    protected User $finance;

    protected User $operator;

    protected User $salesManager;

    protected User $technician;

    protected User $courier;

    protected Warehouse $warehouse;

    protected Company $supplier;

    protected Company $foreignSupplier;

    protected Product $printer;

    protected Product $labels;

    protected function setUpPurchaseOrders(): void
    {
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['name' => 'Rustam Admin'])->assignRole('admin');
        $this->purchaser = User::factory()->create(['name' => 'Bekzod Taʼminot'])->assignRole('purchase-manager');
        $this->finance = User::factory()->create(['name' => 'Feruza Finance'])->assignRole('finance');
        $this->operator = User::factory()->create(['name' => 'Olga Operator'])->assignRole('operator');
        $this->salesManager = User::factory()->create(['name' => 'Aziza Karimova'])->assignRole('sales-manager');
        $this->technician = User::factory()->create(['name' => 'Timur Texnik'])->assignRole('technical-service');
        $this->courier = User::factory()->create(['name' => 'Kamol Courier'])->assignRole('delivery');

        $this->warehouse = Warehouse::factory()->create(['code' => 'TSH-01', 'name' => 'Toshkent markaziy ombori', 'external_1c_id' => 'wh-1']);
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);
        Setting::create(['key' => PurchaseOrderWorkflow::THRESHOLD_SETTING, 'value' => 10_000_000]);

        $this->supplier = Company::factory()->supplier()->create(['legal_name' => 'Texno Distribyutsiya MChJ', 'tax_id' => '302678901', 'external_1c_id' => 'sup-1']);
        $this->foreignSupplier = Company::factory()->supplier()->create([
            'legal_name' => 'Gulf Barcode Supplies FZE', 'tax_id' => null, 'is_foreign' => true, 'country' => 'AE', 'foreign_registration_no' => 'JAFZ-1',
        ]);

        $this->printer = Product::factory()->equipment()->create(['sku' => 'ZD421', 'name' => 'Zebra ZD421', 'unit' => 'pcs', 'vat_rate' => 12, 'external_1c_id' => 'p-1']);
        $this->labels = Product::factory()->create(['sku' => 'ML-58', 'name' => 'Termoetiketka 58×40', 'unit' => 'roll', 'vat_rate' => 12, 'external_1c_id' => 'p-2']);
    }

    protected function workflow(): PurchaseOrderWorkflow
    {
        return app(PurchaseOrderWorkflow::class);
    }

    /**
     * A draft for the domestic supplier with the given [product, qty, price] lines.
     *
     * @param  list<array{0: Product, 1: int|float, 2: int|float|null}>  $lines
     */
    protected function draft(array $lines = [], ?User $by = null, ?Company $supplier = null): PurchaseOrder
    {
        return $this->workflow()->create($by ?? $this->purchaser, ['company_id' => ($supplier ?? $this->supplier)->id], array_map(
            fn (array $line): array => ['product_id' => $line[0]->id, 'qty' => $line[1], 'unit_price' => $line[2]],
            $lines,
        ));
    }

    /**
     * Total 2 × 4 000 000 = 8 000 000: under the threshold (auto-approved).
     */
    protected function smallDraft(?User $by = null): PurchaseOrder
    {
        return $this->draft([[$this->printer, 2, 4_000_000]], $by);
    }

    /**
     * Total 3 × 5 000 000 = 15 000 000: above the threshold (needs an admin).
     */
    protected function largeDraft(?User $by = null): PurchaseOrder
    {
        return $this->draft([[$this->printer, 3, 5_000_000]], $by);
    }

    protected function pending(?User $by = null): PurchaseOrder
    {
        return $this->workflow()->submit($this->largeDraft($by), $by ?? $this->purchaser);
    }

    protected function approved(?User $by = null): PurchaseOrder
    {
        return $this->workflow()->submit($this->smallDraft($by), $by ?? $this->purchaser);
    }

    /**
     * A receipt of the PO's first line in $status, $qty received.
     */
    protected function receipt(PurchaseOrder $purchaseOrder, string $status, float $qty = 1): GoodsReceipt
    {
        $receipt = GoodsReceipt::factory()->create(['purchase_order_id' => $purchaseOrder->id, 'status' => $status]);
        $line = $purchaseOrder->items()->first();
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'purchase_order_item_id' => $line->id, 'product_id' => $line->product_id, 'qty_received' => $qty]);

        return $receipt;
    }
}
