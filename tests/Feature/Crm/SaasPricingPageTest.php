<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Products\SaasPricing;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Pricing\SaasCalculator;
use Database\Factories\ProductFactory;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * CRM SaaS pricing form (S3, user 2026-10-31): /crm/products/{product}/saas-pricing, admin only via the existing
 * admin-only gate (no new permission); products outside the SaaS category tree are a 404.
 */
class SaasPricingPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $vps;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->vps = Product::factory()->saas()->create(['name' => 'Bulutli VPS', 'base_price' => 290_000]);
    }

    public function test_only_admins_open_it_and_no_permission_was_added(): void
    {
        $this->actingAs($this->admin)->get(route('crm.products.saas-pricing', $this->vps))
            ->assertOk()->assertSee(__('saas.form.title'))->assertSee('vCPU');

        foreach (['sales-manager', 'operator', 'finance', 'delivery', 'technical-service', 'purchase-manager'] as $role) {
            $user = User::factory()->create()->assignRole($role);
            $this->actingAs($user)->get(route('crm.products.saas-pricing', $this->vps))->assertForbidden();
        }

        $operator = User::factory()->create()->assignRole('operator');
        Livewire::actingAs($operator)->test(SaasPricing::class, ['product' => $this->vps])->assertForbidden();
        $this->assertSame(65, Permission::count());
    }

    public function test_products_outside_the_saas_tree_are_not_found(): void
    {
        $server = Product::factory()->equipment()->create(['category_id' => Category::factory()->create(['icon' => 'server'])->id]);

        $this->actingAs($this->admin)->get(route('crm.products.saas-pricing', $server))->assertNotFound();
        $this->actingAs($this->admin)->get('/crm/products/999999/saas-pricing')->assertNotFound();
    }

    public function test_the_products_list_links_saas_products_for_admins_only(): void
    {
        $plain = Product::factory()->create(['name' => 'Oddiy etiketka']);

        $this->actingAs($this->admin)->get(route('crm.products'))->assertOk()
            ->assertSee('data-saas-pricing-link="'.$this->vps->id.'"', false)
            ->assertDontSee('data-saas-pricing-link="'.$plain->id.'"', false);

        $this->actingAs(User::factory()->create()->assignRole('operator'))->get(route('crm.products'))->assertOk()
            ->assertDontSee('data-saas-products', false);
    }

    public function test_saving_changed_rates_recalculates_the_from_price(): void
    {
        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSet('resources.0.key', 'vcpu')
            ->set('resources.0.price', '50 000')
            ->assertSet('unsaved', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('unsaved', false)
            ->assertSet('stalePresets', []);

        $vps = $this->vps->fresh();
        // 2 × 50 000 + 4 × 25 000.
        $this->assertSame(200_000, $vps->saas_from_price);
        $this->assertSame(50_000, $vps->saas_pricing['resources'][0]['price']);
        $this->assertSame(200_000, app(SaasCalculator::class)->fromPrice($vps));
    }

    public function test_resources_options_periods_and_presets_can_be_edited(): void
    {
        $component = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->call('addResource', 'toggle')
            ->set('resources.4.key', 'ipv4')
            ->set('resources.4.label.uz', 'Qoʻshimcha IP')
            ->set('resources.4.price', '20000')
            ->call('moveResource', 4, -1)
            ->call('addOption', 4)
            ->set('resources.4.options.2.code', 'ubuntu')
            ->set('resources.4.options.2.label.uz', 'Ubuntu')
            ->set('resources.4.options.2.price', '0')
            ->call('removeOption', 4, 1)
            ->call('addPeriod')
            ->set('periods.3.months', '24')
            ->set('periods.3.discount', '15')
            ->call('removePeriod', 1)
            ->call('addPreset')
            ->set('presets.1.label.uz', 'Web')
            ->set('presets.1.label.ru', 'Сайт');

        $uid = $component->get('resources.0.uid');
        $component->set("presets.1.values.{$uid}", '3')
            ->call('save')
            ->assertHasNoErrors();

        $pricing = $this->vps->fresh()->saas_pricing;
        $this->assertSame(['vcpu', 'ram', 'backup', 'ipv4', 'os'], array_column($pricing['resources'], 'key'));
        $this->assertSame(['linux', 'ubuntu'], array_column($pricing['resources'][4]['options'], 'code'));
        $this->assertSame([1, 12, 24], array_column($pricing['periods'], 'months'));
        $this->assertSame(['uz' => 'Web', 'ru' => 'Сайт'], $pricing['presets'][1]['label']);
        $this->assertSame(['vcpu' => 3, 'ram' => 4, 'backup' => false, 'ipv4' => false, 'os' => 'linux'], $pricing['presets'][1]['values']);

        $component->set('resources.0.type', 'select')->assertSet('resources.0.options.0.code', '');
    }

    public function test_invalid_rates_are_refused_with_inline_errors_and_nothing_is_saved(): void
    {
        $before = $this->vps->saas_pricing;

        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->set('resources.0.label.uz', '')
            ->set('resources.0.price', '12.5')
            ->set('resources.1.default', '5')
            ->set('resources.1.max', '127')
            ->set('resources.3.options.1.code', 'linux')
            ->set('periods.0.months', '2')
            ->set('periods.1.discount', '100')
            ->call('addPreset')
            ->set('presets.1.label.uz', 'kichik ofis')
            ->call('save')
            ->assertHasErrors(['resources.0.label.uz', 'resources.0.price', 'resources.1.default', 'resources.1.max', 'resources.3.options.1.code', 'periods', 'periods.1.discount', 'presets.1.label.uz'])
            ->assertSee('data-error-summary', false)
            ->assertSee('aria-describedby="sp-resources-0-price-error"', false)
            ->assertSee('id="sp-resources-0-price-error"', false);

        $this->assertSame($before, $this->vps->fresh()->saas_pricing);
    }

    public function test_presets_that_no_longer_fit_are_warned_about_and_kept(): void
    {
        $component = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->set('resources.0.max', '3')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('stalePresets', ['office' => 'Kichik ofis'])
            ->assertSee('data-stale-presets', false);

        $product = $this->vps->fresh();
        $this->assertSame(ProductFactory::saasPricing()['presets'][0]['values'], $product->saas_pricing['presets'][0]['values']);
        $this->assertSame([], app(SaasCalculator::class)->shopPayload($product, 'uz')['presets']);
        $component->assertSet('presets.0.label.uz', 'Kichik ofis')
            ->assertSee('data-preset-hidden', false)
            ->assertSee(__('saas.form.issue_range', ['min' => 1, 'max' => 3, 'step' => 1]))
            ->assertSeeHtml('data-save-status')
            ->assertSee(trans_choice('saas.form.status_saved_stale', 1, ['count' => 1]));

        // After a reload the hidden preset is still flagged.
        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $product])
            ->assertSet('stalePresets', ['office' => 'Kichik ofis'])
            ->assertSee('data-preset-hidden', false);
    }

    public function test_new_resources_and_type_changes_give_presets_the_default_and_pickers_have_no_blank(): void
    {
        $component = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->call('addResource', 'range');
        $uid = $component->get('resources.4.uid');

        $component->assertSet("presets.0.values.{$uid}", '1')
            ->assertDispatched('saas-focus', id: 'sp-resources-4-key');

        // Changing the type resets every preset's value to the new default; changed limits don't.
        $component->set('resources.2.type', 'select')
            ->assertSet('resources.2.options', fn (array $options): bool => count($options) === 2)
            ->assertSet('presets.0.values.'.$component->get('resources.2.uid'), '');
        $component->set('resources.2.type', 'toggle')
            ->assertSet('presets.0.values.'.$component->get('resources.2.uid'), '0');
        $vcpu = $component->get('resources.0.uid');
        $component->set('resources.0.min', '5')->assertSet("presets.0.values.{$vcpu}", '4');

        $html = $component->html();
        $this->assertSame(0, preg_match('/<select id="sp-preset-0-[a-z0-9]+"[^>]*>\s*<option value="">/', $html), 'A preset picker offers a blank value.');
    }

    public function test_cards_collapse_on_load_and_dependent_fields_send_on_blur(): void
    {
        $component = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSee('aria-expanded="false" aria-controls="sp-res-', false)
            ->assertDontSee('wire:model.live.blur="resources.0.key"', false)
            ->assertSee(__('saas.form.types.range').' · 1–32', false);

        $component->call('toggleResource', $component->get('resources.0.uid'))
            ->assertSee('wire:model.live.blur="resources.0.key"', false)
            ->assertSee('wire:model.live.blur="resources.0.label.uz"', false)
            ->assertSee('wire:model="resources.0.label.ru"', false);

        $component->call('toggleResource', $component->get('resources.3.uid'))
            ->assertSee('wire:model.live.blur="resources.3.options.0.code"', false)
            ->assertSee('wire:model.live.blur="resources.3.options.0.label.uz"', false);
    }

    public function test_focus_moves_after_remove_and_move_and_filled_resources_ask_first(): void
    {
        $component = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps]);
        $ram = $component->get('resources.1.uid');
        $vcpu = $component->get('resources.0.uid');

        $component->call('moveResource', 1, -1)
            ->assertDispatched('saas-focus', id: "sp-res-{$ram}-down")
            ->assertSee(__('saas.form.moved', ['n' => 1]));
        $component->call('moveResource', 0, 1)->assertDispatched('saas-focus', id: "sp-res-{$ram}-down");

        $component->call('removeResource', 0)->assertDispatched('saas-focus', id: "sp-res-{$ram}-toggle");
        $this->assertArrayNotHasKey($vcpu, $component->get('presets.0.values'));

        $component->assertDontSee('wire:click="removeResource(0)"', false);
        $component->call('addResource', 'range')->assertSee('wire:click="removeResource(3)"', false);
        $component->call('removePeriod', 2)->assertDispatched('saas-focus', id: 'sp-add-period');
        $component->call('addPreset')->assertDispatched('saas-focus', id: 'sp-presets-1-label-uz');
    }

    public function test_the_only_one_month_period_cannot_be_removed(): void
    {
        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSee('data-required-period', false)
            ->call('removePeriod', 0)
            ->assertCount('periods', 3);
    }

    public function test_the_result_card_prices_the_form_and_high_discounts_are_flagged(): void
    {
        $nbsp = "\u{00A0}";

        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSee("190{$nbsp}000", false)
            ->assertSee(__('saas.form.result_row', ['monthly' => "171{$nbsp}000", 'total' => "2{$nbsp}052{$nbsp}000"]), false)
            ->set('resources.0.price', '50000')
            ->assertSee(__('saas.form.per_month', ['price' => "200{$nbsp}000"]), false)
            ->set('periods.2.discount', '40')
            ->assertSee(__('saas.validation.discount_high', ['item' => __('saas.validation.period_item', ['n' => 3]), 'discount' => 40]))
            ->set('resources.1.max', '127')
            ->assertSee('data-result-invalid', false);
    }

    public function test_the_remove_confirm_mentions_presets_only_when_there_are_some(): void
    {
        $withPresets = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps]);
        $withPresets->assertSee((string) Js::from(trans_choice('saas.form.remove_resource_body_presets', 1, ['name' => 'vCPU', 'count' => 1])), false);

        $pricing = ProductFactory::saasPricing();
        $pricing['presets'] = [];
        $hosting = Product::factory()->saas($pricing)->create();

        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $hosting])
            ->assertSee((string) Js::from(__('saas.form.remove_resource_body', ['name' => 'vCPU'])), false)
            ->assertDontSee((string) Js::from(trans_choice('saas.form.remove_resource_body_presets', 0, ['name' => 'vCPU', 'count' => 0])), false);
    }

    public function test_the_card_summary_uses_the_plural_unit_and_crossed_limits_give_one_error(): void
    {
        App::setLocale('ru');
        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSee('1–32 ядра', false)
            ->assertDontSee('1–32 ядро', false);

        App::setLocale('en');
        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSee('1–32 cores', false);

        App::setLocale('uz');
        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->set('resources.0.min', '50')
            ->call('save')
            ->assertHasErrors(['resources.0.max'])
            ->assertHasNoErrors(['resources.0.default']);
    }

    public function test_limits_names_in_messages_and_the_page_title(): void
    {
        $component = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->call('removeOption', 3, 1)
            ->set('resources.1.max', '127')
            ->call('save')
            ->assertHasErrors(['resources.3.options', 'resources.1.max'])
            ->assertSee(__('saas.validation.resource_item_named', ['n' => 2, 'name' => 'RAM']))
            ->assertSet('statusTone', 'bad')
            ->assertSee('wire:key="error-summary-1"', false);

        $component->call('save')->assertSee('wire:key="error-summary-2"', false);

        $this->actingAs($this->admin)->get(route('crm.products.saas-pricing', $this->vps))
            ->assertSee('<title>'.e(__('saas.form.page_title', ['product' => 'Bulutli VPS'])), false)
            ->assertSee('aria-current="page"', false);

        $full = Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps]);
        foreach (range(1, 20) as $i) {
            $full->call('addPreset');
        }
        $full->assertCount('presets', 20)->assertSee(__('saas.form.at_most', ['max' => 20]));
    }

    public function test_turning_the_calculator_off_shows_the_1c_price_again(): void
    {
        $this->get(route('shop.product', $this->vps))->assertSee("190\u{00A0}000 soʻm");

        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $this->vps])
            ->assertSee('data-action="turn-off"', false)
            ->call('turnOff')
            ->assertSee('data-calculator-off', false);

        $product = $this->vps->fresh();
        $this->assertNull($product->saas_pricing);
        $this->assertNull($product->saas_from_price);
        $this->assertFalse(app(SaasCalculator::class)->isCalculable($product));

        auth()->logout();
        app()->forgetScopedInstances();
        $this->get(route('shop.product', $product))->assertSee("290\u{00A0}000 soʻm")->assertDontSee("190\u{00A0}000");
    }

    public function test_a_saas_product_without_rates_can_get_a_calculator(): void
    {
        $plain = Product::factory()->service()->create(['category_id' => $this->vps->category_id, 'unit' => 'month']);

        Livewire::actingAs($this->admin)->test(SaasPricing::class, ['product' => $plain])
            ->assertSee('data-calculator-off', false)
            ->assertDontSee('data-action="turn-off"', false)
            ->set('resources.0.key', 'users')
            ->set('resources.0.label.uz', 'Foydalanuvchilar')
            ->set('resources.0.unit', 'user')
            ->set('resources.0.price', '95000')
            ->set('resources.0.default', '5')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(475_000, $plain->fresh()->saas_from_price);
    }
}
