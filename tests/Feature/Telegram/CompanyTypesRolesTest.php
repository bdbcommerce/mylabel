<?php

namespace Tests\Feature\Telegram;

use App\Enums\ContactStatus;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PurchaseOrderStatus;
use App\Livewire\Crm\Clients\Show;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Contacts\ParticipantRoles;
use App\Services\Telegram\InitData;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Client-card types ↔ participant roles (user, 2026-10-24: "sync roles + guard").
 */
class CompanyTypesRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function manager(): User
    {
        return tap(User::factory()->create())->assignRole('admin'); // S8: supplier-only cards are edited by suppliers.manage holders (admin here), no longer by operators.
    }

    private function company(bool $buyer = true, bool $supplier = false): Company
    {
        return Company::factory()->create(['is_client' => $buyer, 'is_supplier' => $supplier, 'is_transport' => false, 'is_other' => false]);
    }

    private function contactOf(Company ...$companies): User
    {
        $user = User::factory()->create(['email' => null]);

        foreach ($companies as $company) {
            CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'status' => ContactStatus::Active]);
        }

        app(ParticipantRoles::class)->sync($user);

        return $user->refresh();
    }

    /**
     * @param  array<string, bool>  $types
     */
    private function saveTypes(Company $company, array $types): Testable
    {
        return Livewire::actingAs($this->manager())->test(Show::class, ['company' => $company])
            ->set('types', array_merge(['buyer' => false, 'supplier' => false, 'transport' => false, 'other' => false], $types))
            ->call('saveTypes');
    }

    /**
     * @return list<string>
     */
    private function roles(User $user): array
    {
        return $user->refresh()->getRoleNames()->sort()->values()->all();
    }

    public function test_saving_types_re_syncs_every_contacts_participant_roles(): void
    {
        $company = $this->company(buyer: true);
        $first = $this->contactOf($company);
        $second = $this->contactOf($company);
        $this->assertSame(['customer'], $this->roles($first));

        $this->saveTypes($company, ['buyer' => true, 'supplier' => true])->assertHasNoErrors();
        $this->assertSame(['customer', 'supplier'], $this->roles($first));
        $this->assertSame(['customer', 'supplier'], $this->roles($second));

        $this->saveTypes($company->refresh(), ['supplier' => true, 'transport' => true])->assertHasNoErrors();
        $this->assertSame(['supplier'], $this->roles($first));

        $this->saveTypes($company->refresh(), ['other' => true])->assertHasNoErrors();
        $this->assertSame([], $this->roles($first), 'Transport / other carry no participant role.');
    }

    public function test_a_contact_of_several_companies_keeps_the_union_of_their_types(): void
    {
        $shop = $this->company(buyer: true);
        $wholesaler = $this->company(buyer: true, supplier: true);
        $person = $this->contactOf($shop, $wholesaler);
        $this->assertSame(['customer', 'supplier'], $this->roles($person));

        $this->saveTypes($wholesaler, ['buyer' => true])->assertHasNoErrors();
        $this->assertSame(['customer'], $this->roles($person));

        $this->saveTypes($shop, ['other' => true])->assertHasNoErrors();
        $this->assertSame(['customer'], $this->roles($person), 'Still a buyer through the wholesaler.');
    }

    public function test_pending_contacts_and_staff_are_left_alone(): void
    {
        $company = $this->company(buyer: true);
        $pending = User::factory()->create();
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $pending->id, 'status' => ContactStatus::Pending]);
        $staff = tap(User::factory()->create())->assignRole('sales-manager');
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $staff->id, 'status' => ContactStatus::Active]);

        $this->saveTypes($company, ['buyer' => true, 'supplier' => true])->assertHasNoErrors();

        $this->assertSame([], $this->roles($pending));
        $this->assertSame(['sales-manager'], $this->roles($staff));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function openBuyerDocuments(): array
    {
        return [
            'draft offer' => ['offer', OfferStatus::Draft->value],
            'sent offer' => ['offer', OfferStatus::Sent->value],
            'new order' => ['order', OrderStatus::New->value],
            'accepted order' => ['order', OrderStatus::Accepted->value],
        ];
    }

    #[DataProvider('openBuyerDocuments')]
    public function test_buyer_cannot_be_removed_while_offers_or_orders_are_open(string $kind, string $status): void
    {
        $company = $this->company(buyer: true);
        $contact = $this->contactOf($company);
        ($kind === 'offer' ? Offer::factory() : Order::factory())->create(['company_id' => $company->id, 'status' => $status]);

        $this->saveTypes($company, ['other' => true])
            ->assertHasErrors('types')
            ->assertSee(trans_choice('crm.company_card.types_blocked_buyer', 1, ['count' => 1]));

        $this->assertTrue($company->refresh()->is_client);
        $this->assertSame(['customer'], $this->roles($contact));
    }

    public function test_the_buyer_message_counts_offers_and_orders_together_and_closed_ones_do_not_block(): void
    {
        $company = $this->company(buyer: true);
        Offer::factory()->create(['company_id' => $company->id, 'status' => OfferStatus::Sent]);
        Order::factory()->create(['company_id' => $company->id, 'status' => OrderStatus::New]);
        Order::factory()->create(['company_id' => $company->id, 'status' => OrderStatus::Delivered]);
        Offer::factory()->create(['company_id' => $company->id, 'status' => OfferStatus::Rejected]);

        $this->saveTypes($company, ['other' => true])->assertSee(trans_choice('crm.company_card.types_blocked_buyer', 2, ['count' => 2]));

        Offer::where('company_id', $company->id)->update(['status' => OfferStatus::Expired]);
        Order::where('company_id', $company->id)->update(['status' => OrderStatus::Cancelled]);

        $this->saveTypes($company->refresh(), ['other' => true])->assertHasNoErrors();
        $this->assertFalse($company->refresh()->is_client);
    }

    public function test_supplier_cannot_be_removed_while_purchase_orders_are_open(): void
    {
        $company = $this->company(buyer: false, supplier: true);
        PurchaseOrder::factory()->create(['company_id' => $company->id, 'status' => PurchaseOrderStatus::PartiallyReceived]);
        PurchaseOrder::factory()->create(['company_id' => $company->id, 'status' => PurchaseOrderStatus::Received]);

        $this->saveTypes($company, ['other' => true])
            ->assertHasErrors('types')
            ->assertSee(trans_choice('crm.company_card.types_blocked_supplier', 1, ['count' => 1]));
        $this->assertTrue($company->refresh()->is_supplier);

        PurchaseOrder::where('company_id', $company->id)->update(['status' => PurchaseOrderStatus::Closed]);
        $this->saveTypes($company->refresh(), ['other' => true])->assertHasNoErrors();
        $this->assertFalse($company->refresh()->is_supplier);
    }

    public function test_mini_app_sections_follow_the_saved_types(): void
    {
        config(['services.telegram.bot_token' => 'mini-app-token']);
        $company = $this->company(buyer: true, supplier: true);
        $contact = $this->contactOf($company);
        $contact->forceFill(['phone' => '998901234567', 'telegram_chat_id' => 610009999])->save();
        $initData = InitData::sign(['auth_date' => (string) now()->getTimestamp(), 'user' => json_encode(['id' => 610009999, 'first_name' => 'Aziz'])], 'mini-app-token');
        $api = fn (string $route) => $this->getJson(route($route), ['Authorization' => 'tma '.$initData]);

        $api('mini-app.purchase-orders')->assertOk();

        $this->saveTypes($company, ['buyer' => true])->assertHasNoErrors();

        $api('mini-app.purchase-orders')->assertForbidden();
        $api('mini-app.offers')->assertOk();
        $this->assertNotContains('purchase_orders', $api('mini-app.sections')->json('sections.*.key'));
    }
}
