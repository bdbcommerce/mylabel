<?php

namespace Tests\Feature\Pricing;

use App\Models\Category;
use App\Models\Product;
use App\Services\Pricing\SaasCalculator;
use App\Services\Pricing\SaasPricing;
use App\Services\Pricing\SaasPricingValidator;
use Database\Factories\ProductFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * SaaS calculator (S3, user 2026-10-31): monthly = Σ range price × value + toggles on + chosen option; the period
 * discount applies to that monthly total, whole sum half up; total = monthly × months; VAT via DocumentTotals.
 */
class SaasCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private SaasCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = app(SaasCalculator::class);
    }

    public function test_the_default_quote_is_the_default_configuration_for_one_month(): void
    {
        $product = Product::factory()->saas()->create();

        $quote = $this->calculator->defaultQuote($product);

        // 2 × 45 000 + 4 × 25 000, backup off, Linux 0.
        $this->assertSame(['vcpu' => 2, 'ram' => 4, 'backup' => false, 'os' => 'linux'], $quote->values);
        $this->assertSame([1, 0, 190_000, 190_000, 190_000], [$quote->months, $quote->discountPercent, $quote->monthlyBeforeDiscount, $quote->monthlyPrice, $quote->total]);
        $this->assertSame(20_357, $quote->vatAmount);
        $this->assertSame(190_000, $this->calculator->fromPrice($product));
        $this->assertSame(190_000, $product->saas_from_price);
    }

    public function test_toggles_select_options_and_each_period_discount(): void
    {
        $product = Product::factory()->saas()->create();
        $values = ['vcpu' => 4, 'ram' => 8, 'backup' => true, 'os' => 'win'];
        // 4 × 45 000 + 8 × 25 000 + 60 000 + 180 000 = 620 000.
        $cases = [1 => [0, 620_000], 6 => [5, 589_000], 12 => [10, 558_000]];

        foreach ($cases as $months => [$discount, $monthly]) {
            $quote = $this->calculator->quote($product, $values, $months);

            $this->assertSame(620_000, $quote->monthlyBeforeDiscount);
            $this->assertSame($discount, $quote->discountPercent);
            $this->assertSame($monthly, $quote->monthlyPrice, "{$months} months");
            $this->assertSame($monthly * $months, $quote->total);
        }

        // VAT contained in the 12-month total: 6 696 000 × 12 / 112.
        $this->assertSame(717_429, $this->calculator->quote($product, $values, 12)->vatAmount);
    }

    public function test_the_discount_rounds_to_whole_sum_half_up(): void
    {
        $pricing = $this->pricing(price: 1_010, periods: [['months' => 1, 'discount' => 0], ['months' => 3, 'discount' => 5], ['months' => 6, 'discount' => 15]]);
        $product = Product::factory()->saas($pricing)->create();

        // 1 010 × 0.95 = 959.5 → 960 (half up); 1 010 × 0.85 = 858.5 → 859; 1 030 × 0.95 = 978.5 → 979.
        $this->assertSame(960, $this->calculator->quote($product, ['units' => 1], 3)->monthlyPrice);
        $this->assertSame(859, $this->calculator->quote($product, ['units' => 1], 6)->monthlyPrice);
        $this->assertSame(2_880, $this->calculator->quote($product, ['units' => 1], 3)->total);

        $pricing['resources'][0]['price'] = 1_030;
        $product->update(['saas_pricing' => $pricing]);
        $this->assertSame(979, app(SaasCalculator::class)->quote($product->fresh(), ['units' => 1], 3)->monthlyPrice);
    }

    public function test_missing_values_take_defaults_and_form_values_are_accepted(): void
    {
        $product = Product::factory()->saas()->create();

        $quote = $this->calculator->quote($product, ['vcpu' => '3', 'backup' => '1'], 6);

        $this->assertSame(['vcpu' => 3, 'ram' => 4, 'backup' => true, 'os' => 'linux'], $quote->values);
        $this->assertSame(295_000, $quote->monthlyBeforeDiscount);
        $this->assertSame(280_250, $quote->monthlyPrice);
    }

    public function test_it_refuses_unknown_keys_off_range_off_step_unknown_options_and_periods(): void
    {
        $product = Product::factory()->saas()->create();
        $refused = [
            [['cpu' => 2], 1, 'values.cpu'],
            [['vcpu' => 0], 1, 'values.vcpu'],
            [['vcpu' => 33], 1, 'values.vcpu'],
            [['vcpu' => 2.5], 1, 'values.vcpu'],
            [['ram' => 5], 1, 'values.ram'],
            [['os' => 'freebsd'], 1, 'values.os'],
            [['backup' => 'yes'], 1, 'values.backup'],
            [[], 3, 'months'],
            [[], 0, 'months'],
        ];

        foreach ($refused as [$values, $months, $key]) {
            try {
                $this->calculator->quote($product, $values, $months);
                $this->fail("Expected a refusal for {$key}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($key, $exception->errors());
            }
        }
    }

    public function test_only_valid_rates_in_the_saas_category_tree_are_calculable(): void
    {
        $cloud = Category::factory()->create(['icon' => SaasCalculator::CATEGORY_ICON]);
        $sub = Category::factory()->childOf($cloud)->create(['icon' => null]);
        $servers = Category::factory()->create(['icon' => 'server']);
        $pricing = ProductFactory::saasPricing();

        $inSub = Product::factory()->create(['category_id' => $sub->id, 'saas_pricing' => $pricing]);
        $server = Product::factory()->equipment()->create(['category_id' => $servers->id, 'saas_pricing' => $pricing]);
        $noRates = Product::factory()->create(['category_id' => $sub->id]);
        $broken = Product::factory()->create(['category_id' => $sub->id, 'saas_pricing' => ['resources' => []]]);

        $this->assertTrue($this->calculator->isCalculable($inSub));
        $this->assertFalse($this->calculator->isCalculable($server));
        $this->assertFalse($this->calculator->isCalculable($noRates));
        $this->assertFalse($this->calculator->isCalculable($broken));
        $this->assertNull($this->calculator->fromPrice($server));
        $this->assertNull($this->calculator->shopPayload($server, 'uz'));
        $this->assertEqualsCanonicalizing([$cloud->id, $sub->id], SaasCalculator::saasCategoryIds());

        $this->expectException(ValidationException::class);
        $this->calculator->quote($server, [], 1);
    }

    public function test_the_configuration_text_follows_units_and_language(): void
    {
        $product = Product::factory()->saas()->create();
        $nbsp = "\u{00A0}";

        $this->assertSame('2 vCPU · 4 GB RAM · Linux · 1 oy', $this->calculator->defaultQuote($product)->configurationText('uz'));
        $this->assertSame('4 vCPU · 8 ГБ ОЗУ · Бэкап · Windows Server · 12 мес. (−10%)',
            $this->calculator->quote($product, ['vcpu' => 4, 'ram' => 8, 'backup' => true, 'os' => 'win'], 12)->configurationText('ru'));
        $this->assertSame('2 vCPU · 4 GB RAM · Linux · 6 months (−5%)', $this->calculator->quote($product, [], 6)->configurationText('en'));

        $users = $this->pricing(unit: 'user', max: 2_000);
        $users['resources'][0]['label'] = ['uz' => 'Foydalanuvchilar'];
        $hosting = Product::factory()->saas($users)->create();
        $this->assertSame('5 пользователей · 1 мес.', $this->calculator->quote($hosting, ['units' => 5], 1)->configurationText('ru'));
        $this->assertSame('2 пользователя · 1 мес.', $this->calculator->quote($hosting, ['units' => 2], 1)->configurationText('ru'));
        $this->assertSame("1{$nbsp}500 users · 1 month", $this->calculator->quote($hosting, ['units' => 1_500], 1)->configurationText('en'));
    }

    public function test_the_shop_payload_is_localised_and_drops_presets_that_no_longer_fit(): void
    {
        $pricing = ProductFactory::saasPricing();
        $pricing['presets'][] = ['key' => 'big', 'label' => ['uz' => 'Katta'], 'values' => ['vcpu' => 64, 'ram' => 8, 'backup' => true, 'os' => 'linux']];
        $pricing['resources'][1]['hint'] = ['uz' => 'Xotira'];
        $product = Product::factory()->saas($pricing)->create();

        $payload = $this->calculator->shopPayload($product, 'ru');

        $this->assertSame(['vcpu', 'ram', 'backup', 'os'], array_column($payload['resources'], 'key'));
        $this->assertSame('ОЗУ', $payload['resources'][1]['label']);
        $this->assertSame('Xotira', $payload['resources'][1]['hint']);
        $this->assertNull($payload['resources'][0]['hint']);
        $this->assertSame(['code' => 'core', 'forms' => ['ядро', 'ядра', 'ядер'], 'summary' => 'label'], $payload['resources'][0]['unit']);
        $this->assertSame([['code' => 'linux', 'label' => 'Linux', 'price' => 0], ['code' => 'win', 'label' => 'Windows Server', 'price' => 180_000]], $payload['resources'][3]['options']);
        $this->assertSame([1, 6, 12], array_column($payload['periods'], 'months'));
        $this->assertSame(['office'], array_column($payload['presets'], 'key'));
        $this->assertSame('Kichik ofis', $payload['presets'][0]['label']);
        $this->assertSame(['vcpu' => 2, 'ram' => 4, 'backup' => false, 'os' => 'linux'], $payload['defaults']);
        $this->assertSame(190_000, $payload['quote']['monthly_price']);
        $this->assertSame('2 vCPU · 4 ГБ ОЗУ · Linux · 1 мес.', $payload['quote']['configuration']);
        $this->assertSame('Small office', $this->calculator->shopPayload($product, 'en')['presets'][0]['label']);
    }

    public function test_the_rates_are_validated(): void
    {
        $valid = ProductFactory::saasPricing();
        $this->assertSame([], SaasPricingValidator::errors($valid));

        $broken = $valid;
        $broken['resources'][0] = ['key' => 'vcpu', 'type' => 'range', 'label' => ['uz' => ' '], 'unit' => 'core', 'price' => -1, 'min' => 1, 'max' => 32, 'step' => 2, 'default' => 2];
        $broken['resources'][1]['key'] = 'vcpu';
        $broken['resources'][3]['options'][1]['code'] = 'linux';
        $broken['periods'] = [['months' => 6, 'discount' => 100], ['months' => 6, 'discount' => 5]];
        $broken['presets'][] = ['key' => 'second', 'label' => ['uz' => 'kichik OFIS'], 'values' => []];

        $errors = SaasPricingValidator::errors($broken);

        foreach (['resources.0.label.uz', 'resources.0.price', 'resources.0.max', 'resources.0.default', 'resources.1.key', 'resources.3.options.1.code',
            'periods.0.discount', 'periods.1.months', 'periods', 'presets.1.label.uz'] as $path) {
            $this->assertArrayHasKey($path, $errors, $path);
        }
        $this->assertNull(SaasPricing::tryFrom($broken));
        $this->assertSame([], SaasPricingValidator::errors($this->pricing(min: 5, max: 5)), 'A fixed value (min = max) is allowed.');

        // A choice needs 2 options; discounts up to 90 %, above 30 % only a warning.
        $oneOption = $valid;
        array_pop($oneOption['resources'][3]['options']);
        $this->assertArrayHasKey('resources.3.options', SaasPricingValidator::errors($oneOption));
        $discounts = $valid;
        $discounts['periods'][1]['discount'] = 91;
        $discounts['periods'][2]['discount'] = 45;
        $this->assertSame(['periods.1.discount'], array_keys(SaasPricingValidator::errors($discounts)));
        $this->assertSame(['periods.2.discount'], array_keys(SaasPricingValidator::warnings($discounts)));
        $discounts['periods'][1]['discount'] = 90;
        $this->assertSame([], SaasPricingValidator::errors($discounts));
        $this->assertSame(['periods.1.discount', 'periods.2.discount'], array_keys(SaasPricingValidator::warnings($discounts)));

        // Messages name the resource.
        $named = $valid;
        $named['resources'][1]['price'] = -1;
        $this->assertStringContainsString('(RAM)', SaasPricingValidator::errors($named)['resources.1.price']);
    }

    /**
     * One range resource "units".
     *
     * @param  list<array{months: int, discount: int}>|null  $periods
     * @return array<string, mixed>
     */
    private function pricing(int $price = 1_000, string $unit = 'pcs', int $min = 1, int $max = 100, ?array $periods = null): array
    {
        return [
            'resources' => [['key' => 'units', 'type' => 'range', 'label' => ['uz' => 'Birlik'], 'unit' => $unit, 'price' => $price, 'min' => $min, 'max' => $max, 'step' => 1, 'default' => $min]],
            'periods' => $periods ?? [['months' => 1, 'discount' => 0]],
            'presets' => [],
        ];
    }
}
