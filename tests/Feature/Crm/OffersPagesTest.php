<?php

namespace Tests\Feature\Crm;

use App\Enums\OfferStatus;
use App\Enums\PriceSource;
use App\Livewire\Crm\Offers\Create;
use App\Livewire\Crm\Offers\Form;
use App\Livewire\Crm\Offers\Index;
use App\Livewire\Crm\Offers\Show;
use App\Models\Company;
use App\Models\Offer;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Documents\OfferWorkflow;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class OffersPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->operator = User::factory()->create()->assignRole('operator');
        $this->company = Company::factory()->create(['legal_name' => 'Chilonzor Print MChJ']);
        $this->product = Product::factory()->create(['sku' => 'HP-CF259A', 'name' => 'HP 59A toner', 'base_price' => 1_500_000]);
    }

    private function draft(?User $actor = null): Offer
    {
        return app(OfferWorkflow::class)->create($actor ?? $this->operator, ['company_id' => $this->company->id], [
            ['product_id' => $this->product->id, 'qty' => 2],
        ]);
    }

    private function emptyDraft(): Offer
    {
        return app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id], []);
    }

    private function sent(): Offer
    {
        return app(OfferWorkflow::class)->send($this->draft(), $this->operator);
    }

    /**
     * The list page's query count must not grow with the number of rows (QA 2026-10-19, DB performance batch).
     */
    public function test_index_query_count_does_not_grow_with_the_rows(): void
    {
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->operator)->get(route('crm.offers'))->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $this->sent();
        $this->draft();
        $countQueries(); // warm the permission and settings caches
        $few = $countQueries();

        foreach (range(1, 12) as $i) {
            $i % 2 ? $this->sent() : $this->draft();
        }
        $many = $countQueries();

        $this->assertSame($few, $many, "Offers list: {$few} queries for 2 rows, {$many} for 14 rows.");
        $this->assertLessThanOrEqual(30, $many);
    }

    public function test_index_searches_by_number_and_client_and_filters_by_status(): void
    {
        $draft = $this->draft();
        $sent = $this->sent();
        $other = app(OfferWorkflow::class)->create($this->operator, ['company_id' => Company::factory()->create(['legal_name' => 'Navoiy Savdo AJ'])->id], []);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->assertSee([$draft->number, $sent->number, $other->number])
            ->set('search', 'Navoiy')
            ->assertSee($other->number)->assertDontSee($draft->number)
            ->set('search', $sent->number)
            ->assertSee($sent->number)->assertDontSee($draft->number)
            ->set('search', '')
            ->call('filterByStatus', 'draft')
            ->assertSee($draft->number)->assertDontSee($sent->number)
            ->set('status', 'not-a-status')
            ->assertSee([$draft->number, $sent->number]);
    }

    public function test_new_button_only_for_offers_manage(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers'))->assertSee(route('crm.offers.create'));

        $viewer = User::factory()->create();
        $viewer->givePermissionTo(['crm.access', 'offers.view']);
        $this->actingAs($viewer)->get(route('crm.offers'))->assertOk()->assertDontSee(route('crm.offers.create'));
        $this->actingAs($viewer)->get(route('crm.offers.create'))->assertForbidden();
    }

    public function test_index_flags_overdue_sent_offers(): void
    {
        $offer = $this->sent();
        $offer->update(['valid_until' => today()->subDay()]);

        $this->actingAs($this->operator)->get(route('crm.offers'))->assertSee(__('crm.offers.overdue'));
    }

    public function test_index_is_mobile_first(): void
    {
        $this->draft();

        $this->actingAs($this->operator)->get(route('crm.offers'))
            ->assertOk()
            ->assertSee('divide-y divide-line @4xl:hidden', false)
            ->assertSee('hidden overflow-x-auto @4xl:block', false)
            ->assertSee('class="min-h-11 w-full border-none bg-transparent text-base', false)
            ->assertSee('min-h-11 w-full cursor-pointer rounded-[9px] border border-line bg-white px-3 text-base', false);
    }

    public function test_show_renders_lines_totals_history_and_only_allowed_actions(): void
    {
        $draft = $this->draft();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $draft))
            ->assertOk()
            ->assertSee(['HP 59A toner', '3'."\u{00A0}".'000'."\u{00A0}".'000', __('crm.documents.total_incl_vat'), __('crm.documents.vat_of_which', ['rate' => 12])])
            ->assertSee([__('crm.offers.actions.edit'), __('crm.offer_ui.send'), __('crm.offers.actions.delete')])
            ->assertDontSee([__('crm.offer_ui.create_order'), __('crm.offer_ui.reject')]);

        $sent = $this->sent();
        $this->actingAs($this->operator)->get(route('crm.offers.show', $sent))
            ->assertSee([__('crm.offer_ui.create_order'), __('crm.offer_ui.reject'), __('crm.offers.locked_hint')])
            ->assertDontSee([__('crm.offer_ui.send'), __('crm.offers.actions.delete'), route('crm.offers.edit', $sent)]);
    }

    public function test_show_send_accept_and_link_to_the_order(): void
    {
        $offer = $this->draft();

        $component = Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('offer.status', OfferStatus::Sent)
            ->call('createOrder')
            ->assertHasNoErrors();

        $order = $offer->fresh()->order;
        $this->assertNotNull($order);
        $this->assertSame(OfferStatus::Accepted, $offer->fresh()->status);
        $component->assertRedirect(route('crm.orders.show', $order));

        // The offer page now links to the order ("Open order" and the details row).
        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee([$order->number, __('crm.offers.resulting_order'), route('crm.orders.show', $order)]);
    }

    public function test_show_reject_with_reason(): void
    {
        $offer = $this->sent();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->call('reject', 'Price too high')
            ->assertHasNoErrors()
            ->assertSet('offer.status', OfferStatus::Rejected);

        $this->assertSame('Price too high', $offer->statusHistory()->latest('id')->value('comment'));
    }

    public function test_show_reports_a_concurrent_change_instead_of_failing(): void
    {
        $offer = $this->sent();
        $component = Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer]);

        app(OfferWorkflow::class)->reject($offer, $this->operator);

        $component->call('createOrder')
            ->assertHasErrors('transition')
            ->assertSet('offer.status', OfferStatus::Rejected);
        $this->assertNull($offer->fresh()->order);
    }

    public function test_wrong_status_is_explained_and_missing_permission_is_forbidden(): void
    {
        $draft = $this->draft();
        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $draft])->call('createOrder')->assertHasErrors('transition');
        $sent = $this->sent();
        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $sent])->call('delete')->assertHasErrors('transition');
        $this->assertSame(OfferStatus::Draft, $draft->fresh()->status);
        $this->assertNotSoftDeleted($sent);

        $readOnly = User::factory()->create();
        $readOnly->givePermissionTo(['crm.access', 'offers.view']);
        $offer = $this->draft();
        $offer->update(['created_by' => $readOnly->id]);

        Livewire::actingAs($readOnly)->test(Show::class, ['offer' => $offer])->call('send')->assertForbidden();
    }

    public function test_delete_draft_redirects_to_the_list(): void
    {
        $offer = $this->draft();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->call('delete')
            ->assertRedirect(route('crm.offers'));

        $this->assertSoftDeleted($offer);
    }

    public function test_form_creates_a_draft_with_resolved_and_manual_prices(): void
    {
        $agreement = PriceAgreement::factory()->active()->for($this->company)->create(['valid_from' => today(), 'valid_to' => today()->addYear()]);
        PriceAgreementItem::factory()->for($agreement)->for($this->product)->create(['price' => 1_190_000]);
        $other = Product::factory()->create(['sku' => 'EPS-T00S14A', 'base_price' => 150_000]);
        $warehouse = Warehouse::factory()->create();
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => $warehouse->id]);
        StockBalance::factory()->for($this->product)->for($warehouse)->create(['on_hand' => 7]);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->assertSet('validUntil', today()->addDays(14)->toDateString())
            ->set('clientSearch', 'Chilonzor')
            ->assertSee('Chilonzor Print MChJ')
            ->call('selectClient', $this->company->id)
            ->call('continueToLines');

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => Offer::sole()])
            ->set('productSearch', 'HP-CF259A')
            ->assertSee(['HP 59A toner', __('crm.documents.price_source.agreement'), __('crm.offer_editor.in_stock', ['qty' => 7])])
            ->call('addProduct', $this->product->id)
            ->assertSet('lines.0.unit_price', '1190000')
            ->assertSet('lines.0.price_source', PriceSource::Agreement->value)
            ->set('lines.0.qty', '20')
            ->call('addProduct', $other->id)
            ->set('lines.1.unit_price', '139000')
            ->assertSet('lines.1.manual', true)
            ->set('lines.1.qty', '10')
            ->assertSet('lines.1.unit_price', '139000')
            ->assertSee('25'."\u{00A0}".'190'."\u{00A0}".'000')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertSet('dirty', false)
            ->assertSet('statusMessage', __('crm.offer_editor.saved'));

        $offer = Offer::sole();
        $this->assertSame(OfferStatus::Draft, $offer->status);
        $this->assertSame($agreement->id, $offer->price_agreement_id);
        $this->assertSame([PriceSource::Agreement, PriceSource::Manual], $offer->items->pluck('price_source')->all());
        $this->assertSame(25_190_000.0, (float) $offer->total);
    }

    public function test_reset_price_returns_a_manual_line_to_the_automatic_price(): void
    {
        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->emptyDraft()])
            ->call('addProduct', $this->product->id)
            ->set('lines.0.unit_price', '1000')
            ->assertSet('lines.0.manual', true)
            ->call('resetPrice', 0)
            ->assertSet('lines.0.manual', false)
            ->assertSet('lines.0.unit_price', '1500000');
    }

    public function test_form_validates_quantity_and_client(): void
    {
        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('continueToLines')
            ->assertHasErrors(['companyId' => 'required']);
        $this->assertSame(0, Offer::count());

        $offer = $this->emptyDraft();
        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('addProduct', $this->product->id)
            ->set('lines.0.qty', '0')
            ->call('save')
            ->assertHasErrors(['lines.0.qty']);

        $this->assertSame(0, $offer->items()->count());
    }

    public function test_blocked_clients_are_not_offered_in_the_picker(): void
    {
        $blocked = Company::factory()->blocked()->create(['legal_name' => 'Blocked Client MChJ']);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->set('clientSearch', 'Client MChJ')
            ->assertDontSee('Blocked Client MChJ')
            ->call('selectClient', $blocked->id)
            ->assertSet('companyId', null);
    }

    public function test_sales_manager_may_quote_any_active_client(): void
    {
        $salesManager = User::factory()->create()->assignRole('sales-manager');
        $foreignClient = Company::factory()->managedBy(User::factory()->create()->assignRole('sales-manager'))->create();

        Livewire::actingAs($salesManager)->test(Create::class)
            ->call('selectClient', $foreignClient->id)
            ->call('continueToLines')
            ->assertHasNoErrors();

        $offer = Offer::sole();
        Livewire::actingAs($salesManager)->test(Form::class, ['offer' => $offer])
            ->call('addProduct', $this->product->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($foreignClient->manager_id, $offer->manager_id);
        $this->assertSame($salesManager->id, $offer->created_by);
        $this->actingAs($salesManager)->get(route('crm.offers.show', $offer))->assertOk();
    }

    public function test_edit_loads_the_draft_and_saves_changes(): void
    {
        $offer = $this->draft();

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSet('companyId', $this->company->id)
            ->assertSet('lines.0.qty', '2')
            ->set('lines.0.qty', '3')
            ->set('notes', 'Deliver to the back door')
            ->call('applyHeader')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect()
            ->assertSet('lines.0.qty', '3');

        $offer->refresh();
        $this->assertSame(4_500_000.0, (float) $offer->total);
        $this->assertSame('Deliver to the back door', $offer->notes);
    }

    public function test_sent_offers_cannot_be_edited(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.edit', $this->sent()))->assertForbidden();
    }

    public function test_form_is_mobile_first(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.create'))
            ->assertOk()
            ->assertSee('min-h-11 w-full border-none bg-transparent text-base text-ink outline-none sm:min-h-0', false);

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $this->draft()))
            ->assertOk()
            ->assertSee('doc-action inline-flex min-h-11 w-full', false)
            ->assertSee('@container overflow-hidden rounded-[14px]', false);
    }

    public function test_sidebar_marks_offers_active_on_offer_pages(): void
    {
        $this->actingAs($this->operator)->get(route('crm.offers.show', $this->draft()))
            ->assertSee('href="'.route('crm.offers').'"', false)
            ->assertSee('aria-current="page"', false);
    }
}
