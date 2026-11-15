<?php

namespace Database\Factories;

use App\Enums\ProductBadge;
use App\Enums\ProductKind;
use App\Enums\ProductStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\SaasPricing;
use App\Services\Shop\Slug;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sku' => $sku = fake()->unique()->bothify('??-#####'),
            'name' => $name = 'Termoetiketka '.fake()->randomElement(['58×40', '43×25', '30×20', '100×150']).' mm, '.fake()->bothify('##0').' dona',
            'slug' => Slug::from("{$name}-{$sku}"),
            'unit' => 'pcs',
            'base_price' => fake()->numberBetween(150, 1500) * 1000,
            'vat_rate' => 12,
            'category_id' => Category::factory(),
            'brand_id' => Brand::factory(),
            'kind' => ProductKind::Consumable,
            'is_serialized' => false,
            'min_order_qty' => 1,
            'pack_qty' => 1,
            'country_of_origin' => fake()->randomElement(['CN', 'JP', 'VN', 'PH', 'MY']),
            'status' => ProductStatus::Active,
            'source_system' => '1c',
        ];
    }

    /**
     * A serialized device (label printer, scanner, data terminal) priced 3.5M–12M UZS.
     */
    public function equipment(): static
    {
        return $this->state(fn (array $attributes): array => [
            'name' => fake()->randomElement(['Zebra ZD', 'TSC TE', 'Honeywell Voyager ', 'Urovo DT']).fake()->bothify('###'),
            'kind' => ProductKind::Equipment,
            'is_serialized' => true,
            'warranty_months' => 12,
            'base_price' => fake()->numberBetween(35, 120) * 100_000,
        ]);
    }

    public function consumable(): static
    {
        return $this->state(fn (array $attributes): array => ['kind' => ProductKind::Consumable, 'is_serialized' => false]);
    }

    public function sparePart(): static
    {
        return $this->state(fn (array $attributes): array => ['kind' => ProductKind::SparePart, 'is_serialized' => false, 'warranty_months' => 3]);
    }

    public function service(): static
    {
        return $this->state(fn (array $attributes): array => ['kind' => ProductKind::Service, 'is_serialized' => false, 'unit' => 'hour']);
    }

    /**
     * One shop badge (CRM-owned; default "hit").
     */
    public function badge(ProductBadge $badge = ProductBadge::Hit): static
    {
        return $this->state(fn (array $attributes): array => ['badge' => $badge]);
    }

    /**
     * A monthly SaaS product with calculator rates in a "cloud" category (S3). Default rates: vCPU 45 000 × 1–32
     * (default 2), RAM 25 000 × 2–128 step 2 (default 4), Backup toggle 60 000 (off), OS Linux 0 / Windows 180 000;
     * periods 1 / 6 (−5%) / 12 (−10%) months; one preset. From price 190 000.
     *
     * @param  array<string, mixed>|null  $pricing
     */
    public function saas(?array $pricing = null): static
    {
        $pricing ??= self::saasPricing();

        return $this->state(fn (array $attributes): array => [
            'kind' => ProductKind::Service,
            'unit' => 'month',
            'category_id' => Category::factory()->state(['icon' => SaasCalculator::CATEGORY_ICON]),
            'saas_pricing' => $pricing,
            'saas_from_price' => SaasCalculator::fromPriceFor(SaasPricing::fromArray($pricing)),
        ]);
    }

    /**
     * The default rates of saas().
     *
     * @return array<string, mixed>
     */
    public static function saasPricing(): array
    {
        return [
            'resources' => [
                ['key' => 'vcpu', 'type' => 'range', 'label' => ['uz' => 'vCPU'], 'unit' => 'core', 'price' => 45_000, 'min' => 1, 'max' => 32, 'step' => 1, 'default' => 2],
                ['key' => 'ram', 'type' => 'range', 'label' => ['uz' => 'RAM', 'ru' => 'ОЗУ'], 'unit' => 'GB', 'price' => 25_000, 'min' => 2, 'max' => 128, 'step' => 2, 'default' => 4],
                ['key' => 'backup', 'type' => 'toggle', 'label' => ['uz' => 'Backup', 'ru' => 'Бэкап'], 'price' => 60_000, 'default' => false],
                ['key' => 'os', 'type' => 'select', 'label' => ['uz' => 'Operatsion tizim'], 'options' => [
                    ['code' => 'linux', 'label' => ['uz' => 'Linux'], 'price' => 0],
                    ['code' => 'win', 'label' => ['uz' => 'Windows Server'], 'price' => 180_000],
                ], 'default' => 'linux'],
            ],
            'periods' => [['months' => 1, 'discount' => 0], ['months' => 6, 'discount' => 5], ['months' => 12, 'discount' => 10]],
            'presets' => [
                ['key' => 'office', 'label' => ['uz' => 'Kichik ofis', 'en' => 'Small office'], 'values' => ['vcpu' => 4, 'ram' => 8, 'backup' => true, 'os' => 'linux']],
            ],
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ProductStatus::Draft]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ProductStatus::Archived]);
    }
}
