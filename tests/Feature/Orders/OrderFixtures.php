<?php

namespace Tests\Feature\Orders;

use App\Enums\AddressType;
use App\Enums\ContactRole;
use App\Enums\ContractType;
use App\Models\Company;
use App\Models\Order;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Documents\OrderWorkflow;
use App\Services\Settings\CompanyDetails;
use Database\Seeders\RolePermissionSeeder;

/**
 * Staff of every role, a default warehouse (TSH-01), an annual client with a contact and a delivery address, a
 * per-order client, and three products: a printer with 5 in stock, a toner with none, and a service. Call
 * setUpOrders() from setUp() (after parent::setUp()).
 */
trait OrderFixtures
{
    protected User $admin;

    protected User $operator;

    protected User $salesManager;

    protected User $otherManager;

    protected User $finance;

    protected User $courier;

    protected User $contact;

    protected Company $annualClient;

    protected Company $perOrderClient;

    protected PriceType $priceType;

    protected Warehouse $warehouse;

    protected Product $printer;

    protected Product $toner;

    protected Product $service;

    protected function setUpOrders(): void
    {
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['name' => 'Rustam Admin'])->assignRole('admin');
        $this->operator = User::factory()->create(['name' => 'Olga Operator'])->assignRole('operator');
        $this->salesManager = User::factory()->create(['name' => 'Aziza Karimova'])->assignRole('sales-manager');
        $this->otherManager = User::factory()->create(['name' => 'Sherzod Qosimov'])->assignRole('sales-manager');
        $this->finance = User::factory()->create(['name' => 'Feruza Finance'])->assignRole('finance');
        $this->courier = User::factory()->create(['name' => 'Kamol Courier'])->assignRole('delivery');

        $this->priceType = PriceType::factory()->create(['name' => 'Mijoz']);
        $this->warehouse = Warehouse::factory()->create(['code' => 'TSH-01', 'name' => 'Toshkent markaziy ombori']);
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $this->warehouse->id]);

        $this->annualClient = Company::factory()->managedBy($this->salesManager)->create([
            'legal_name' => '"SAMARQAND AGRO INVEST" MChJ', 'short_name' => 'Samarqand Agro', 'tax_id' => '307654321',
            'price_type_id' => $this->priceType->id, 'payment_terms_days' => 14, 'contract_type' => ContractType::Annual,
        ]);
        $this->annualClient->addresses()->create(['type' => AddressType::Delivery, 'address' => 'Samarqand sh., Registon koʻchasi, 15-uy', 'is_default' => true]);
        $this->contact = User::factory()->create(['name' => 'Dilshod Rahimov', 'locale' => 'ru'])->assignRole('customer');
        $this->annualClient->contacts()->attach($this->contact->id, ['contact_role' => ContactRole::Supply->value, 'position' => 'Taʼminotchi']);
        $this->annualClient->makeDefaultContact($this->contact);

        $this->perOrderClient = Company::factory()->managedBy($this->otherManager)->perOrderContract()->create([
            'legal_name' => '"NAVOIY SAVDO" MChJ', 'tax_id' => '308111222', 'price_type_id' => $this->priceType->id,
        ]);

        $this->printer = Product::factory()->equipment()->create(['sku' => 'HP-W1A53A', 'name' => 'HP LaserJet Pro M404dn', 'base_price' => 6_900_000, 'vat_rate' => 12]);
        $this->toner = Product::factory()->consumable()->create(['sku' => 'HP-CF259A', 'name' => 'HP 59A toner', 'base_price' => 1_290_000, 'vat_rate' => 12]);
        $this->service = Product::factory()->service()->create(['sku' => 'SRV-SETUP', 'name' => 'Printer setup', 'base_price' => 250_000, 'vat_rate' => 12]);

        foreach ([$this->printer, $this->toner, $this->service] as $product) {
            ProductPrice::factory()->create(['product_id' => $product->id, 'price_type_id' => $this->priceType->id, 'price' => (float) $product->base_price]);
        }

        StockBalance::factory()->create(['product_id' => $this->printer->id, 'warehouse_id' => $this->warehouse->id, 'on_hand' => 5]);

        CompanyDetails::save(['legal_name' => '"MYLABEL TRADE" MChJ', 'tax_id' => '305123456', 'director_name' => 'Rustam Aliyev']);
    }

    /**
     * A new direct order with lines, created and saved through the workflow.
     *
     * @param  list<array{0: Product, 1: int|float}>  $lines
     */
    protected function newOrder(?Company $company = null, array $lines = [], ?User $actor = null): Order
    {
        $workflow = app(OrderWorkflow::class);
        $actor ??= $this->operator;
        $order = $workflow->createDirect($actor, ['company_id' => ($company ?? $this->annualClient)->id]);

        if ($lines !== []) {
            $workflow->update($order, $actor, ['contact_user_id' => $order->contact_user_id], array_map(fn (array $line): array => ['product_id' => $line[0]->id, 'qty' => $line[1]], $lines));
        }

        return $order->fresh();
    }

    protected function acceptedOrder(?Company $company = null, array $lines = []): Order
    {
        $order = $this->newOrder($company, $lines ?: [[$this->printer, 2]]);

        return app(OrderWorkflow::class)->accept($order, $this->operator)->fresh();
    }
}
