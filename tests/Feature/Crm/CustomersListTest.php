<?php

namespace Tests\Feature\Crm;

use App\Enums\CompanyStatus;
use App\Livewire\Crm\Clients\Index;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S8 customers / suppliers lists: who opens which, everyone sees every client, chips (Mine, Unassigned, Blocked,
 * Waiting, Archived), search by name/STIR/phone, Take from the list with the race message.
 */
class CustomersListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role, string $name = ''): User
    {
        return User::factory()->create($name !== '' ? ['name' => $name] : [])->assignRole($role);
    }

    public function test_each_role_opens_the_lists_its_permissions_allow(): void
    {
        foreach (['admin' => [200, 200], 'sales-manager' => [200, 403], 'operator' => [200, 403], 'finance' => [200, 200], 'technical-service' => [200, 200], 'purchase-manager' => [403, 200], 'delivery' => [403, 403]] as $role => [$customers, $suppliers]) {
            $user = $this->staff($role);
            $this->actingAs($user)->get(route('crm.customers'))->assertStatus($customers);
            $this->actingAs($user)->get(route('crm.suppliers'))->assertStatus($suppliers);
        }
    }

    public function test_sales_managers_see_every_client_and_the_chips_filter_them(): void
    {
        $me = $this->staff('sales-manager');
        $other = $this->staff('sales-manager', 'Kamola Yusupova');
        $mine = Company::factory()->managedBy($me)->create(['legal_name' => 'Mening Mijozim']);
        $theirs = Company::factory()->managedBy($other)->create(['legal_name' => 'Boshqa Mijoz']);
        $free = Company::factory()->create(['legal_name' => 'Egasiz Mijoz', 'manager_id' => null]);
        $blocked = Company::factory()->blocked()->create(['legal_name' => 'Bloklangan Mijoz']);
        $pending = Company::factory()->pendingRegistration()->create(['legal_name' => 'Kutilayotgan Mijoz']);
        $archived = Company::factory()->create(['legal_name' => 'Arxiv Mijoz']);
        $archived->delete();
        $supplierOnly = Company::factory()->supplier()->create(['legal_name' => 'Faqat Taminotchi']);

        $list = Livewire::actingAs($me)->test(Index::class, ['mode' => 'customers'])
            ->assertSee(['Mening Mijozim', 'Boshqa Mijoz', 'Egasiz Mijoz', 'Bloklangan Mijoz'])
            ->assertDontSee(['Kutilayotgan Mijoz', 'Arxiv Mijoz', 'Faqat Taminotchi']);

        $list->call('setFilter', 'mine')->assertSee('Mening Mijozim')->assertDontSee('Boshqa Mijoz');
        $list->call('setFilter', 'unassigned')->assertSee('Egasiz Mijoz')->assertDontSee('Mening Mijozim');
        $list->call('setFilter', 'blocked')->assertSee('Bloklangan Mijoz')->assertDontSee('Egasiz Mijoz');
        $list->call('setFilter', 'pending')->assertSee('Kutilayotgan Mijoz')->assertDontSee('Bloklangan Mijoz');
        $list->call('setFilter', 'archived')->assertSee('Arxiv Mijoz')->assertDontSee('Kutilayotgan Mijoz');

        $counts = $list->instance()->counts;
        $this->assertSame([4, 1, 2, 1, 1, 1], [$counts['total'], $counts['mine'], $counts['unassigned'], $counts['blocked'], $counts['pending'], $counts['archived']]);

        Livewire::actingAs($this->staff('purchase-manager'))->test(Index::class, ['mode' => 'suppliers'])
            ->assertSee('Faqat Taminotchi')->assertDontSee('Mening Mijozim');
        unset($theirs, $free, $blocked, $pending, $supplierOnly, $mine);
    }

    public function test_search_matches_name_stir_and_company_or_contact_phones_from_three_characters(): void
    {
        $admin = $this->staff('admin');
        Company::factory()->create(['legal_name' => 'Baraka Market MChJ', 'tax_id' => '305111222', 'phone' => '998711234567']);
        $other = Company::factory()->create(['legal_name' => 'Oila Supermarket']);
        $contact = User::factory()->create(['phone' => '998935556677']);
        CompanyUser::create(['company_id' => $other->id, 'user_id' => $contact->id, 'status' => 'active']);

        $list = Livewire::actingAs($admin)->test(Index::class, ['mode' => 'customers']);
        $list->set('search', 'ba')->assertSee('Oila Supermarket');
        $list->set('search', 'barak')->assertSee('Baraka Market')->assertDontSee('Oila Supermarket');
        $list->set('search', '305111')->assertSee('Baraka Market')->assertDontSee('Oila Supermarket');
        $list->set('search', '+998 71 123')->assertSee('Baraka Market')->assertDontSee('Oila Supermarket');
        $list->set('search', '93 555 66')->assertSee('Oila Supermarket')->assertDontSee('Baraka Market');
    }

    public function test_a_sales_manager_takes_an_unassigned_client_and_a_second_one_is_told_who_was_faster(): void
    {
        $first = $this->staff('sales-manager', 'Dilshod Rahimov');
        $second = $this->staff('sales-manager');
        $company = Company::factory()->create(['manager_id' => null]);

        Livewire::actingAs($second)->test(Index::class, ['mode' => 'customers'])->assertSee('data-action="take"', false);
        Livewire::actingAs($first)->test(Index::class, ['mode' => 'customers'])->call('take', $company->id)->assertSet('takeError', null);
        $this->assertSame($first->id, $company->fresh()->manager_id);
        $this->assertSame('manager', $company->statusHistory()->sole()->meta['field']);

        Livewire::actingAs($second)->test(Index::class, ['mode' => 'customers'])->call('take', $company->id)
            ->assertSet('takeError', __('companies.manager.already_taken', ['name' => 'Dilshod Rahimov']));
        $this->assertSame($first->id, $company->fresh()->manager_id);

        // Admins and operators assign through the card instead; they get no Take.
        Livewire::actingAs($this->staff('operator'))->test(Index::class, ['mode' => 'customers'])->assertDontSee('data-action="take"', false);
        $this->assertSame(CompanyStatus::Active, $company->fresh()->status);
    }

    public function test_suppliers_list_shows_masked_default_bank_and_foreign_country(): void
    {
        $supplier = Company::factory()->supplier()->create(['legal_name' => 'Gulf Barcode', 'is_foreign' => true, 'country' => 'AE', 'foreign_registration_no' => 'JAFZA-1', 'tax_id' => null]);
        $supplier->bankAccounts()->create(['bank_name' => 'Emirates NBD', 'swift' => 'EBILAEAD', 'account_number' => 'AE070331234567890123456', 'currency' => 'USD', 'is_default' => true]);

        Livewire::actingAs($this->staff('finance'))->test(Index::class, ['mode' => 'suppliers'])
            ->assertSee(['Gulf Barcode', 'AE · JAFZA-1', '••••3456', 'Emirates NBD'])
            ->assertDontSee('AE070331234567890123456');
    }
}
