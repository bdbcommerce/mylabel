<?php

namespace Tests\Feature\Crm;

use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Livewire\Crm\Clients\Show;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Companies\CompanyManager;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S8 company card: view access by permission, the edit scope (sales managers own or unassigned clients only; the
 * built saveTypes / setContractType gap closed), 1C-owned details locked once linked, admin-only Dealer price type,
 * admin + finance credit terms, block/unblock and bank accounts (logged, masked for others), admin-only archive with
 * the open-documents guard, restore, manager change, history entries.
 */
class CompanyCardTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $client;

    private PriceType $dealer;

    private User $owner;

    private User $otherManager;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->dealer = PriceType::factory()->create(['code' => 'dealer', 'name' => 'Diler']);
        $this->owner = $this->staff('sales-manager');
        $this->otherManager = $this->staff('sales-manager');
        $this->company = Company::factory()->managedBy($this->owner)->create(['price_type_id' => $this->client->id, 'external_1c_id' => null]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function card(User $user, ?Company $company = null): Testable
    {
        return Livewire::actingAs($user)->test(Show::class, ['company' => $company ?? $this->company]);
    }

    public function test_every_role_with_customers_or_suppliers_view_opens_the_card_and_others_do_not(): void
    {
        foreach (['admin' => 200, 'sales-manager' => 200, 'operator' => 200, 'finance' => 200, 'technical-service' => 200, 'purchase-manager' => 404, 'delivery' => 403] as $role => $status) {
            $this->actingAs($this->staff($role))->get(route('crm.clients.show', $this->company))->assertStatus($status);
        }
    }

    public function test_the_edit_scope_own_or_unassigned_for_sales_managers_all_for_admin_and_operator(): void
    {
        $this->card($this->owner)->assertSee('data-action="edit-details"', false);
        $this->card($this->otherManager)->assertDontSee('data-action="edit-details"', false)->assertSee('data-role-line', false);
        $this->card($this->staff('operator'))->assertSee('data-action="edit-details"', false);
        $this->card($this->staff('finance'))->assertDontSee('data-action="edit-details"', false);

        // The built gap: saveTypes / setContractType checked only customers.manage.
        $this->card($this->otherManager)->set('types.supplier', true)->call('saveTypes')->assertForbidden();
        $this->card($this->otherManager)->call('setContractType', 'per_order')->assertForbidden();
        $this->card($this->owner)->call('setContractType', 'per_order')->assertHasNoErrors();
        $this->assertSame('per_order', $this->company->fresh()->contract_type->value);

        $unassigned = Company::factory()->create(['manager_id' => null]);
        $this->card($this->otherManager, $unassigned)->call('startEdit', 'details')->assertSet('editing', 'details');
    }

    public function test_one_c_owned_details_lock_once_linked_while_the_note_stays_editable(): void
    {
        $this->card($this->owner)->call('startEdit', 'details')
            ->set('details.legal_name', 'Yangi Nom MChJ')->set('details.notes', 'Ichki izoh')
            ->call('saveDetails')->assertHasNoErrors();
        $this->assertSame('Yangi Nom MChJ', $this->company->fresh()->legal_name);

        $this->company->forceFill(['external_1c_id' => 'K-1'])->save();
        $this->card($this->owner)->assertSee('data-change-in-1c', false)
            ->call('startEdit', 'details')->set('details.legal_name', 'Hacked')->set('details.notes', 'Faqat izoh')
            ->call('saveDetails')->assertHasNoErrors();
        $this->assertSame('Yangi Nom MChJ', $this->company->fresh()->legal_name);
        $this->assertSame('Faqat izoh', $this->company->fresh()->notes);
    }

    public function test_only_an_admin_sets_dealer_prices_and_every_change_is_logged(): void
    {
        $this->card($this->owner)->call('startEdit', 'terms')->set('terms.price_type_id', (string) $this->dealer->id)->call('saveTerms')
            ->assertHasErrors('terms.price_type_id');
        $this->assertSame($this->client->id, $this->company->fresh()->price_type_id);

        $this->card($this->staff('operator'))->call('startEdit', 'terms')->set('terms.price_type_id', (string) $this->dealer->id)->call('saveTerms')
            ->assertHasErrors('terms.price_type_id');

        $admin = $this->staff('admin');
        $this->card($admin)->call('startEdit', 'terms')->set('terms.price_type_id', (string) $this->dealer->id)->call('saveTerms')->assertHasNoErrors();
        $this->assertSame($this->dealer->id, $this->company->fresh()->price_type_id);

        $entry = $this->company->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->sole();
        $this->assertEquals(['field' => 'price_type', 'old' => 'Mijoz', 'new' => 'Diler'], $entry->meta);
        $this->assertSame($admin->id, $entry->user_id);

        // A sales manager may downgrade to Client.
        $this->card($this->owner)->call('startEdit', 'terms')->set('terms.price_type_id', (string) $this->client->id)->call('saveTerms')->assertHasNoErrors();
        $this->assertSame($this->client->id, $this->company->fresh()->price_type_id);
    }

    public function test_credit_terms_are_admin_and_finance_only(): void
    {
        // The factory picks random terms (null/7/14/30); start from none so both changes are logged.
        $this->company->forceFill(['payment_terms_days' => null, 'credit_limit' => null])->save();
        $this->card($this->owner)->call('startEdit', 'credit')->assertForbidden();
        $this->card($this->staff('operator'))->call('startEdit', 'credit')->assertForbidden();

        $this->card($this->staff('finance'))->call('startEdit', 'credit')
            ->set('credit.payment_terms_days', '30')->set('credit.credit_limit', '50000000')
            ->call('saveCredit')->assertHasNoErrors();

        $company = $this->company->fresh();
        $this->assertSame(30, $company->payment_terms_days);
        $this->assertSame(50_000_000.0, (float) $company->credit_limit);
        $this->assertSame(['payment_terms_days', 'credit_limit'], $company->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->orderBy('id')->get()->pluck('meta.field')->all());

        $this->card($this->staff('finance'))->call('startEdit', 'credit')->set('credit.payment_terms_days', '400')->call('saveCredit')->assertHasErrors('credit.payment_terms_days');
    }

    public function test_block_and_unblock_by_admin_or_finance_with_reasons(): void
    {
        $this->card($this->owner)->call('block', 'qarz')->assertForbidden();
        $this->card($this->staff('operator'))->call('block', 'qarz')->assertForbidden();

        $finance = $this->staff('finance');
        $this->assertSame(__('companies.errors.reason_required'), $this->card($finance)->instance()->block('', app(CompanyManager::class)));

        $this->card($finance)->call('block', 'Muddati oʻtgan qarz');
        $company = $this->company->fresh();
        $this->assertSame(CompanyStatus::Blocked, $company->status);
        $this->assertSame($finance->id, $company->blocked_by);
        $this->assertFalse($company->isActiveClient(), 'no new offers or orders');
        $this->card($this->owner)->assertSee('data-blocked-banner', false)->assertDontSee('data-action="new-offer"', false);

        $this->card($this->staff('admin'))->call('unblock', 'Toʻlandi');
        $this->assertSame(CompanyStatus::Active, $this->company->fresh()->status);
        $this->assertNull($this->company->fresh()->blocked_at);
        $this->assertSame(['active→blocked', 'blocked→active'], $this->company->statusHistory()->whereNull('event')->orderBy('id')->get()->map(fn ($h) => $h->from_status.'→'.$h->to_status)->all());
    }

    public function test_bank_accounts_finance_and_admin_edit_logged_and_masked_for_others(): void
    {
        $finance = $this->staff('finance');
        $this->card($this->owner)->call('startEdit', 'bank')->assertForbidden();

        $this->card($finance)->call('startEdit', 'bank')
            ->set('bank.bank_name', 'Kapitalbank')->set('bank.mfo', '01158')->set('bank.account_number', '2020 8000 9051 2345 6001')
            ->call('saveBank')->assertHasNoErrors();

        $account = $this->company->bankAccounts()->sole();
        $this->assertSame('20208000905123456001', $account->account_number);
        $this->assertTrue($account->is_default);
        $entry = $this->company->statusHistory()->where('event', DocumentHistoryEvent::FieldChanged)->sole();
        $this->assertSame('bank_account', $entry->meta['field']);
        $this->assertStringContainsString('••••6001', $entry->meta['new']);
        $this->assertStringNotContainsString('20208000905123456001', json_encode($entry->meta));

        $this->card($finance)->call('startEdit', 'bank')->set('bank.bank_name', 'X')->set('bank.mfo', '1')->set('bank.account_number', '123')
            ->call('saveBank')->assertHasErrors(['bank.mfo', 'bank.account_number']);

        $this->card($finance)->assertSee('2020 8000 9051 2345 6001');
        $this->card($this->owner)->assertSee('••••6001')->assertDontSee('2020 8000 9051 2345 6001');

        $this->card($this->staff('admin'))->call('removeBank', $account->id);
        $this->assertSame(0, $this->company->bankAccounts()->count());
    }

    public function test_archive_is_admin_only_refused_with_open_documents_and_restorable(): void
    {
        $admin = $this->staff('admin');
        $this->card($this->owner)->call('archive', 'dublikat')->assertForbidden();

        $offer = Offer::factory()->create(['company_id' => $this->company->id, 'status' => OfferStatus::Draft]);
        $this->assertSame(__('companies.archive.refused'), $this->card($admin)->instance()->archive('dublikat', app(CompanyManager::class)));
        $this->assertFalse($this->company->fresh()->trashed());

        $offer->forceFill(['status' => OfferStatus::Rejected])->save();
        $this->card($admin)->call('archive', 'Dublikat');
        $this->assertTrue(Company::withTrashed()->find($this->company->id)->trashed());

        // Archived: read-only for viewers, restore for admins only.
        $this->actingAs($this->owner)->get(route('crm.clients.show', $this->company))->assertOk()->assertSee(__('companies.role_line.archived'));
        Livewire::actingAs($this->owner)->test(Show::class, ['company' => Company::withTrashed()->find($this->company->id)])->call('restoreCompany')->assertForbidden();
        Livewire::actingAs($admin)->test(Show::class, ['company' => Company::withTrashed()->find($this->company->id)])->call('restoreCompany');
        $this->assertFalse($this->company->fresh()->trashed());
        $this->assertSame([DocumentHistoryEvent::Archived, DocumentHistoryEvent::Restored], $this->company->statusHistory()->whereNotNull('event')->orderBy('id')->pluck('event')->all());
    }

    public function test_admin_changes_the_manager_and_sales_managers_take_unassigned_clients(): void
    {
        $admin = $this->staff('admin');
        $this->card($this->owner)->call('assignManager', (string) $this->otherManager->id)->assertForbidden();
        $this->card($admin)->call('assignManager', (string) $this->otherManager->id);
        $this->assertSame($this->otherManager->id, $this->company->fresh()->manager_id);

        $this->card($admin)->call('assignManager', '');
        $this->card($this->owner)->assertSee('data-action="take"', false)->call('take');
        $this->assertSame($this->owner->id, $this->company->fresh()->manager_id);
        $this->assertSame(3, $this->company->statusHistory()->where('meta->field', 'manager')->count());
    }

    public function test_purchase_managers_edit_suppliers_but_never_tick_buyer(): void
    {
        $supplier = Company::factory()->supplier()->create(['price_type_id' => null]);
        $purchaser = $this->staff('purchase-manager');

        $this->card($purchaser, $supplier)->assertSee('data-action="edit-details"', false)->assertDontSee('data-terms-card', false)
            ->set('types.transport', true)->call('saveTypes')->assertHasNoErrors();
        $this->assertTrue($supplier->fresh()->is_transport);

        $this->card($purchaser, $supplier)->set('types.buyer', true)->call('saveTypes')->assertHasErrors('types');
        $this->assertFalse($supplier->fresh()->is_client);
    }

    public function test_tabs_documents_and_history_render_and_the_documents_tile_links_the_filtered_list(): void
    {
        Offer::factory()->create(['company_id' => $this->company->id, 'manager_id' => $this->owner->id, 'status' => OfferStatus::Draft]);
        $admin = $this->staff('admin');

        foreach (['overview', 'contacts', 'agreements', 'documents', 'history'] as $tab) {
            $this->actingAs($admin)->get(route('crm.clients.show', ['company' => $this->company, 'tab' => $tab]))->assertOk()->assertSee('id="cc-tab-'.$tab.'"', false);
        }

        $this->actingAs($admin)->get(route('crm.clients.show', ['company' => $this->company, 'tab' => 'documents']))
            ->assertSee(route('crm.offers', ['company' => $this->company->id]), false);
        $this->actingAs($admin)->get(route('crm.offers', ['company' => $this->company->id]))->assertOk()->assertSee('data-company-filter', false);

        // Finance has no price-agreements tab? It has price-agreements.view: the tab shows. Technical service doesn't.
        $this->actingAs($this->staff('technical-service'))->get(route('crm.clients.show', $this->company))->assertDontSee('id="cc-tab-agreements"', false);
    }

    public function test_contacts_tab_new_offer_links_prefill_the_client(): void
    {
        $contact = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $contact->id, 'status' => 'active']);

        $this->actingAs($this->otherManager)->get(route('crm.clients.show', $this->company))
            ->assertSee(route('crm.offers.create', ['company' => $this->company->id]), false);
        $this->actingAs($this->otherManager)->get(route('crm.offers.create', ['company' => $this->company->id]))->assertOk()->assertSee($this->company->displayName());
    }
}
