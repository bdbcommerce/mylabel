<?php

namespace Tests\Feature;

use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\ProductStatus;
use App\Livewire\Crm\Offers\Create as OfferCreate;
use App\Livewire\Crm\Orders\Form as OrderForm;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\OfferTemplate;
use App\Models\Order;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\OfferPublicLink;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Registrations\RegistrationReview;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * User 2026-12-05: after a production seed there are no price types, no warehouse and no company details until 1C and
 * the admin fill them in. The admin must not hit a 500 meanwhile: each screen either works or says what to set up.
 */
class ProductionEmptyStateTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Company $client;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->app['env'] = 'production';
        config(['seeding.admin' => ['name' => 'Bosh Admin', 'email' => 'boss@mylabel.uz', 'password' => 'Admin-Secret-2026-abc']]);
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();
        $this->app['env'] = 'testing';

        $this->admin = User::query()->sole();
        // What 1C would bring first: a client without a price type and a product without prices or stock.
        $this->client = Company::factory()->client()->create(['price_type_id' => null, 'manager_id' => null]);
        $this->product = Product::factory()->create([
            'category_id' => Category::query()->where('slug', 'thermal-labels')->value('id'),
            'brand_id' => null, 'status' => ProductStatus::Active, 'slug' => 'termoetiketka-58x40',
        ]);
    }

    public function test_crm_pages_open_without_price_types_warehouse_or_company_details(): void
    {
        $this->actingAs($this->admin);

        foreach (['crm.dashboard', 'crm.offers', 'crm.offers.create', 'crm.orders', 'crm.orders.create', 'crm.customers', 'crm.products',
            'crm.registrations', 'crm.settings', 'crm.settings.offer-templates', 'crm.settings.stock', 'crm.purchase-orders'] as $route) {
            $this->get(route($route))->assertOk();
        }

        $this->get(route('crm.clients.show', $this->client))->assertOk();
        $this->get(route('crm.products.show', $this->product))->assertOk();
    }

    public function test_offer_create_asks_for_a_price_type_instead_of_failing(): void
    {
        Livewire::actingAs($this->admin)->test(OfferCreate::class)
            ->call('selectClient', $this->client->id)
            ->call('continueToLines')
            ->assertHasErrors('priceTypeId');
    }

    public function test_order_accept_says_no_default_warehouse(): void
    {
        $order = Order::factory()->create(['company_id' => $this->client->id, 'status' => OrderStatus::New, 'price_type_id' => null, 'manager_id' => $this->admin->id, 'created_by' => $this->admin->id]);
        $order->items()->create(['line_no' => 1, 'product_id' => $this->product->id, 'name' => $this->product->name, 'unit' => 'pcs', 'qty' => 1, 'unit_price' => 1000, 'line_total' => 1000, 'vat_rate' => 12, 'vat_amount' => 107]);

        $this->actingAs($this->admin)->followingRedirects()->get(route('crm.orders.show', $order))->assertOk();
        $this->actingAs($this->admin)->get(route('crm.orders.edit', $order))->assertOk();

        Livewire::actingAs($this->admin)->test(OrderForm::class, ['order' => $order])
            ->call('acceptOrder')->assertReturned(__('orders.errors.no_warehouse'));

        try {
            app(OrderWorkflow::class)->accept($order, $this->admin);
            $this->fail('Accept must be refused without a warehouse.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('orders.errors.no_warehouse'), $exception->getMessage());
        }

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_a_registration_is_approved_without_any_price_type(): void
    {
        $registration = CompanyRegistration::factory()->create();

        app(RegistrationReview::class)->approve($registration, $this->admin, stirChecked: true);

        $this->assertSame('approved', $registration->fresh()->status->value);
        $this->assertNull($registration->fresh()->company?->price_type_id);
        $this->actingAs($this->admin)->get(route('crm.registrations', ['registration' => $registration->id]))->assertOk();
    }

    /**
     * The seeded template has no signatory name and there are no company details: send, print, PDF and the customer
     * page still work; the signature line prints the position with an empty name.
     */
    public function test_an_offer_on_the_seeded_template_sends_prints_and_opens_without_a_signatory(): void
    {
        $priceType = PriceType::query()->create(['code' => 'client', 'name' => 'Mijoz', 'is_default' => true]);
        $this->client->update(['price_type_id' => $priceType->id]);
        $contact = User::factory()->create()->assignRole('customer');
        $this->client->contacts()->attach($contact->id);
        $template = OfferTemplate::query()->sole();

        $offer = app(OfferWorkflow::class)->create($this->admin, [
            'company_id' => $this->client->id, 'contact_user_id' => $contact->id, 'valid_until' => now()->addDays(14)->toDateString(),
            'language' => 'ru', 'offer_template_id' => $template->id, 'price_type_id' => $priceType->id, 'notes' => null,
        ], [['product_id' => $this->product->id, 'qty' => 2]]);
        $offer = app(OfferWorkflow::class)->send($offer, $this->admin, $contact->id);
        $offer = app(OfferPublicLink::class)->enable($offer);

        $this->assertSame(OfferStatus::Sent, $offer->status);
        $this->actingAs($this->admin)->get(route('crm.offers.print', $offer))->assertOk()->assertSee('Директор');
        $this->actingAs($this->admin)->get(route('crm.offers.pdf', $offer))->assertOk();
        auth()->logout();
        // User 2026-12-06: no director and no signatory = no dangling "Директор:" label on the customer page.
        $this->get($offer->publicUrl())->assertOk()->assertSee('BDB COMMERCE AND SERVICE')->assertDontSee('Директор:', false);
    }

    public function test_shop_pages_work_without_prices_and_without_company_details(): void
    {
        $this->get(route('shop.home'))->assertOk();
        $this->get(route('shop.category', 'thermal-labels'))->assertOk()->assertSee($this->product->name);
        $this->get(route('shop.product', $this->product))->assertOk()->assertSee($this->product->sku);
        $this->get(route('shop.search', ['q' => 'Termoetiketka']))->assertOk();
        $this->get(route('shop.page', 'contacts'))->assertOk();
        $this->get(route('shop.page', 'about'))->assertOk();
        $this->get(route('shop.quote'))->assertOk();
        $this->get('/news')->assertOk();
    }
}
