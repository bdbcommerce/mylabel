<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Offers\Show;
use App\Models\Company;
use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Visibility (user, 2026-10-17): admin & operator see every offer; a sales-manager sees offers where
 * they are the manager or the author; finance and the other roles see none. Out of scope = 404.
 */
class OfferVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $salesManager;

    private Offer $managed;

    private Offer $authored;

    private Offer $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->salesManager = $this->staff('sales-manager');
        $colleague = $this->staff('sales-manager');

        $this->managed = Offer::factory()->for(Company::factory()->managedBy($this->salesManager))->create(['created_by' => $colleague->id]);
        $this->authored = Offer::factory()->for(Company::factory()->managedBy($colleague))->create(['created_by' => $this->salesManager->id]);
        $this->foreign = Offer::factory()->for(Company::factory()->managedBy($colleague))->create(['created_by' => $colleague->id]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /**
     * @return list<string>
     */
    private function visibleIds(User $user): array
    {
        return Offer::visibleTo($user)->orderBy('id')->pluck('id')->all();
    }

    public function test_admin_and_operator_see_every_offer(): void
    {
        $all = Offer::orderBy('id')->pluck('id')->all();

        $this->assertSame($all, $this->visibleIds($this->staff('admin')));
        $this->assertSame($all, $this->visibleIds($this->staff('operator')));
    }

    public function test_sales_manager_sees_offers_they_manage_or_created(): void
    {
        $expected = collect([$this->managed->id, $this->authored->id])->sort()->values()->all();

        $this->assertSame($expected, $this->visibleIds($this->salesManager));
        $this->assertTrue($this->managed->isVisibleTo($this->salesManager));
        $this->assertTrue($this->authored->isVisibleTo($this->salesManager));
        $this->assertFalse($this->foreign->isVisibleTo($this->salesManager));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutOffers(): array
    {
        return ['finance' => ['finance'], 'delivery' => ['delivery'], 'technical-service' => ['technical-service'], 'purchase-manager' => ['purchase-manager']];
    }

    #[DataProvider('rolesWithoutOffers')]
    public function test_roles_without_offers_view_see_nothing_and_are_forbidden(string $role): void
    {
        $user = $this->staff($role);

        $this->assertSame([], $this->visibleIds($user));
        $this->actingAs($user)->get(route('crm.offers'))->assertForbidden();
        $this->actingAs($user)->get(route('crm.offers.show', $this->managed))->assertForbidden();
        $this->actingAs($user)->get(route('crm.offers.create'))->assertForbidden();
    }

    public function test_out_of_scope_offer_is_not_found_for_a_sales_manager(): void
    {
        $this->actingAs($this->salesManager)->get(route('crm.offers.show', $this->foreign))->assertNotFound();
        $this->actingAs($this->salesManager)->get(route('crm.offers.edit', $this->foreign))->assertNotFound();
        $this->actingAs($this->salesManager)->get(route('crm.offers.show', $this->authored))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.offers.edit', $this->managed))->assertOk();
    }

    public function test_out_of_scope_livewire_actions_are_not_found(): void
    {
        Livewire::actingAs($this->salesManager)->test(Show::class, ['offer' => $this->foreign])->assertNotFound();
    }

    public function test_soft_deleted_offers_are_gone_for_everyone(): void
    {
        $this->managed->delete();

        $this->actingAs($this->staff('admin'))->get(route('crm.offers.show', $this->managed))->assertNotFound();
    }

    public function test_index_lists_only_visible_offers(): void
    {
        $this->actingAs($this->salesManager)->get(route('crm.offers'))
            ->assertOk()
            ->assertSee($this->managed->number)
            ->assertSee($this->authored->number)
            ->assertDontSee($this->foreign->number);
    }

    public function test_order_visibility_lets_finance_see_all_and_sales_managers_their_own(): void
    {
        $own = Order::factory()->create(['manager_id' => $this->salesManager->id]);
        $other = Order::factory()->create();

        $this->assertEqualsCanonicalizing([$own->id, $other->id], Order::visibleTo($this->staff('finance'))->pluck('id')->all());
        $this->assertSame([$own->id], Order::visibleTo($this->salesManager)->pluck('id')->all());
        $this->assertSame([], Order::visibleTo($this->staff('delivery'))->pluck('id')->all());
    }
}
