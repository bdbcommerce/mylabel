<?php

namespace Tests\Feature\Crm;

use App\Enums\CompanyStatus;
use App\Enums\ContactStatus;
use App\Enums\ContractType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\PriceAgreementStatus;
use App\Enums\RegistrationStatus;
use App\Livewire\Crm\Clients\Create;
use App\Livewire\Crm\Clients\Show;
use App\Livewire\Crm\Offers\Form as OfferForm;
use App\Livewire\Crm\PriceAgreements\Show as AgreementPage;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Companies\CompanyManager;
use App\Services\Contacts\ParticipantRoles;
use App\Services\Documents\OfferWorkflow;
use App\Services\MiniApp\MiniAppAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Regression tests for the S8 QA FAIL (2026-11-06): D1-D4, L1-L7 and the user decisions of the same day (block keeps
 * participant roles, client credit terms on the order panel, offer-send agreement warning, card save conflict, the
 * agreement line bottom sheet, specific registration links). JS-only behaviour is checked through the markup it runs on.
 */
class S8QaFixesTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $client;

    private User $admin;

    private User $manager;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->admin = User::factory()->create(['name' => 'Bobur Admin'])->assignRole('admin');
        $this->manager = User::factory()->create()->assignRole('sales-manager');
        $this->company = Company::factory()->managedBy($this->manager)->create(['price_type_id' => $this->client->id]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    public function test_d1_tab_keys_focus_the_target_tab_before_selecting_it(): void
    {
        $this->actingAs($this->admin)->get(route('crm.clients.show', $this->company))
            ->assertSee('data-tab-keys', false)
            ->assertSee('target.focus();', false)
            ->assertSee('x-on:keydown.right.prevent="go(1)"', false)
            ->assertDontSee('$focus.focused().click()', false);
    }

    public function test_d2_supplier_mode_and_supplier_only_types_need_suppliers_manage(): void
    {
        foreach (['operator', 'sales-manager'] as $role) {
            $user = $this->staff($role);
            Livewire::actingAs($user)->withQueryParams(['as' => 'supplier'])->test(Create::class)
                ->assertSet('asSupplier', false)->assertSet('types.buyer', true)->assertSet('types.supplier', false)
                ->assertDontSee('data-field="is_foreign"', false);

            Livewire::actingAs($user)->test(Create::class)
                ->set('taxId', $role === 'operator' ? '399000222' : '399000333')->set('legalName', 'Only supplier')
                ->set('types.buyer', false)->set('types.supplier', true)
                ->call('createCompany')->assertHasErrors('types');

            Livewire::actingAs($user)->test(Create::class)
                ->set('isForeign', true)->set('country', 'AE')->set('foreignRegistrationNo', 'X-'.$role)->set('legalName', 'Foreign try')
                ->set('types.buyer', false)->set('types.supplier', true)
                ->call('createCompany')->assertHasErrors('isForeign');
        }

        $this->assertSame(0, Company::where('legal_name', 'Only supplier')->count());

        Livewire::actingAs($this->staff('operator'))->test(Create::class)
            ->set('taxId', '399000444')->set('legalName', 'Both')->set('types.supplier', true)
            ->call('createCompany')->assertHasNoErrors();
        $both = Company::where('tax_id', '399000444')->sole();
        $this->assertTrue($both->is_client && $both->is_supplier);

        // Unticking Buyer would leave a card the operator can't open: refused.
        Livewire::actingAs($this->staff('operator'))->test(Show::class, ['company' => $both])
            ->set('types.buyer', false)->call('saveTypes')->assertHasErrors('types');
        $this->assertTrue($both->fresh()->is_client);

        $this->actingAs($this->staff('operator'))->get(route('crm.customers'))->assertDontSee(route('crm.clients.create', ['as' => 'supplier']), false);
    }

    private function draftAgreement(): PriceAgreement
    {
        $agreement = PriceAgreement::factory()->for($this->company)->create(['created_by' => $this->manager->id, 'manager_id' => $this->manager->id, 'valid_from' => today(), 'valid_to' => today()->addYear()->subDay()]);
        $product = Product::factory()->create(['unit' => 'pcs']);
        PriceAgreementItem::factory()->for($agreement)->for($product)->create(['price' => 90_000]);

        return $agreement;
    }

    public function test_d3_d4_l2_agreement_lines_scroll_box_combobox_units_and_phone_sheet(): void
    {
        $agreement = $this->draftAgreement();
        Product::factory()->create(['name' => 'Termo yorliq 58x40', 'unit' => 'roll']);

        Livewire::actingAs($this->manager)->test(AgreementPage::class, ['agreement' => $agreement])
            ->assertSee('class="relative overflow-x-auto" data-lines-scroll', false)
            ->assertSee('data-line-sheet="1"', false)
            ->assertSee('data-open-sheet="1"', false)
            ->assertSee('· '.__('crm.units.pcs'))
            ->set('productSearch', 'Termo')
            ->assertSee('role="combobox"', false)
            ->assertSee("x-bind:aria-activedescendant=\"active >= 0 ? 'pa-product-option-' + active : null\"", false)
            ->assertSee('x-on:keydown.arrow-down.prevent="move(1)"', false)
            ->assertSee('id="pa-product-option-0" role="option"', false)
            ->assertSee(__('crm.units.roll'));
    }

    public function test_l1_create_is_disabled_while_a_duplicate_shows_and_l6_a_branch_prefills_the_short_name(): void
    {
        Company::factory()->create(['tax_id' => '305111222', 'legal_name' => 'Baraka Market MChJ', 'short_name' => 'Baraka Market']);

        Livewire::actingAs($this->admin)->test(Create::class)
            ->set('taxId', '305111222')->set('legalName', 'Baraka Market MChJ')
            ->assertSee('x-bind:disabled="busy || true"', false)
            ->call('createCompany', 'Chilonzor')
            ->assertHasNoErrors();

        $this->assertSame('Baraka Market — Chilonzor', Company::where('tax_id', '305111222')->latest('id')->first()->short_name);
    }

    public function test_l3_edit_moves_focus_to_the_first_field(): void
    {
        $card = Livewire::actingAs($this->manager)->test(Show::class, ['company' => $this->company]);
        $card->call('startEdit', 'terms')->assertDispatched('crm-focus-field', id: 'f-terms-price-type');
        $card->call('cancelEdit')->call('startEdit', 'contact')->assertDispatched('crm-focus-field', id: 'f-contact-phone');
        $this->actingAs($this->manager)->get(route('crm.clients.show', $this->company))->assertSee('x-on:crm-focus-field.window', false);
    }

    public function test_l4_history_stores_keys_and_reads_in_the_viewers_language(): void
    {
        $this->manager->forceFill(['locale' => 'ru'])->save();
        app()->setLocale('ru');
        app(CompanyManager::class)->saveSalesTerms($this->company, $this->manager, $this->client->id, ContractType::PerOrder);

        $entry = $this->company->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->sole();
        $this->assertEquals(['field' => 'contract_type', 'old' => 'annual', 'new' => 'per_order'], $entry->meta);

        $this->admin->forceFill(['locale' => 'en'])->save();
        $this->actingAs($this->admin)->get(route('crm.clients.show', ['company' => $this->company, 'tab' => 'history']))
            ->assertSee(ContractType::PerOrder->label('en') ?? '', false);
    }

    public function test_l5_phone_card_links_are_44px(): void
    {
        $this->actingAs($this->admin)->get(route('crm.customers'))->assertSee('class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline" data-card-link', false);
        $this->draftAgreement();
        $this->actingAs($this->admin)->get(route('crm.price-agreements'))->assertSee('inline-flex min-h-11 items-center font-mono', false);
    }

    public function test_l7_contact_actions_sit_in_a_row_menu(): void
    {
        $person = User::factory()->create(['name' => 'Akmal']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => ContactStatus::Active]);

        $this->actingAs($this->manager)->get(route('crm.clients.show', ['company' => $this->company, 'tab' => 'contacts']))
            ->assertSee('aria-haspopup="menu"', false)
            ->assertSee('role="menuitem"', false)
            ->assertSee(__('companies.contacts.more', ['name' => 'Akmal']), false)
            // L9: an item's confirm returns focus to ⋮ on Cancel (focus moves there before the item runs).
            ->assertSee('x-on:click.capture="if ($event.target.closest(\'[role=menuitem]\')) { $refs.button.focus(); }"', false)
            ->assertDontSee('@js(', false);
    }

    /**
     * D5 (retest): Blade doesn't compile @js()/@json() inside a component tag's attributes; the raw text reaches Alpine.
     */
    public function test_d5_no_blade_js_directive_inside_a_component_tag(): void
    {
        $offenders = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            // A component tag up to its own ">" closing the opening tag (attribute values may hold "=>").
            preg_match_all('/<x-[\w.:-]+(?:\s+[\w:.@-]+(?:="[^"]*")?)*\s*\/?>/s', file_get_contents($file->getPathname()), $tags);

            foreach ($tags[0] as $tag) {
                if (preg_match('/@(js|json)\(/', $tag) === 1) {
                    $offenders[] = $file->getFilename().': '.mb_substr($tag, 0, 80);
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_l5_latest_documents_links_are_44px_on_phones(): void
    {
        Offer::factory()->create(['company_id' => $this->company->id, 'manager_id' => $this->manager->id]);

        $this->actingAs($this->admin)->get(route('crm.clients.show', ['company' => $this->company, 'tab' => 'documents']))
            ->assertSee('class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0" data-document-link', false);
    }

    public function test_decision_1_a_block_keeps_the_customer_role_and_mini_app_access(): void
    {
        $person = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => ContactStatus::Active]);
        app(ParticipantRoles::class)->sync($person);
        $this->assertTrue($person->fresh()->hasRole('customer'));

        app(CompanyManager::class)->block($this->company, $this->admin, 'Qarz');

        $this->assertSame(CompanyStatus::Blocked, $this->company->fresh()->status);
        $this->assertTrue($person->fresh()->hasRole('customer'));
        $this->assertSame([$this->company->id], app(MiniAppAccess::class)->approvedCompanies($person->fresh())->pluck('id')->all());
        $this->assertFalse($this->company->fresh()->isActiveClient(), 'still no new documents');
    }

    public function test_decision_2a_the_order_panel_shows_the_client_credit_terms(): void
    {
        $this->company->forceFill(['payment_terms_days' => 30, 'credit_limit' => 50_000_000])->save();
        $order = Order::factory()->accepted()->create(['company_id' => $this->company->id, 'manager_id' => $this->manager->id]);

        $this->actingAs($this->admin)->get(route('crm.orders.show', $order))
            ->assertSee('data-client-credit-terms', false)
            ->assertSee('50 000 000');
    }

    public function test_decision_2b_sending_an_offer_valid_past_the_agreement_end_warns(): void
    {
        $operator = $this->staff('operator');
        $product = Product::factory()->create();
        $agreement = PriceAgreement::factory()->for($this->company)->create(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subMonth(), 'valid_to' => today()->addDays(5)]);
        $offer = app(OfferWorkflow::class)->create($operator, ['company_id' => $this->company->id, 'valid_until' => today()->addDays(20)->toDateString()], []);

        $result = Livewire::actingAs($operator)->test(OfferForm::class, ['offer' => $offer])->call('addProduct', $product->id)->call('saveForSend');
        $returned = $result->effects['returns'][0] ?? null;
        $this->assertTrue($returned['ok']);
        $this->assertStringContainsString($agreement->number, $returned['warnings'][0]);

        $agreement->forceFill(['valid_to' => today()->addMonths(2)])->save();
        app()->forgetScopedInstances();
        Livewire::actingAs($operator)->test(OfferForm::class, ['offer' => $offer])->call('saveForSend')->assertReturned(['ok' => true]);
    }

    public function test_decision_2c_a_card_saved_by_someone_else_meanwhile_shows_the_conflict(): void
    {
        $card = Livewire::actingAs($this->manager)->test(Show::class, ['company' => $this->company])
            ->call('startEdit', 'details')->set('details.notes', 'Mening izohim');

        $this->travel(2)->minutes();
        app(CompanyManager::class)->setCreditTerms($this->company, $this->admin, 15, null);

        $card->call('saveDetails')
            ->assertSet('conflict.name', 'Bobur Admin')
            ->assertSee('data-conflict', false);
        $this->assertNull($this->company->fresh()->notes, 'nothing saved');

        $card->call('reloadCard')->assertSet('conflict', null)->assertSet('editing', null);
        $card->call('startEdit', 'details')->set('details.notes', 'Endi saqlanadi')->call('saveDetails')->assertHasNoErrors();
        $this->assertSame('Endi saqlanadi', $this->company->fresh()->notes);
    }

    public function test_decision_2d_pending_contacts_link_their_registration(): void
    {
        $person = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => ContactStatus::Pending]);
        $registration = CompanyRegistration::factory()->create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => RegistrationStatus::Pending]);

        $this->actingAs($this->manager)->get(route('crm.clients.show', ['company' => $this->company, 'tab' => 'contacts']))
            ->assertSee(route('crm.registrations', ['registration' => $registration->id]), false);
    }
}
