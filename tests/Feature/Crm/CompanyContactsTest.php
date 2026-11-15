<?php

namespace Tests\Feature\Crm;

use App\Enums\DocumentHistoryEvent;
use App\Livewire\Crm\Clients\Show;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Companies\CompanyContacts;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S8 contacts (review §3, spec §5): one user per person (a known phone links the person), staff refused, per-link
 * fields vs the person's own, Telegram-verified phone read-only, model-delete detach that asks for a new default,
 * primary company only through makePrimaryCompany(), every change in the company's history, edit scope.
 */
class CompanyContactsTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->manager = User::factory()->create()->assignRole('sales-manager');
        $this->company = Company::factory()->managedBy($this->manager)->create();
    }

    private function contacts(?User $user = null, ?Company $company = null): Testable
    {
        return Livewire::actingAs($user ?? $this->manager)->test(Show::class, ['company' => $company ?? $this->company])->call('setTab', 'contacts');
    }

    public function test_a_new_person_is_added_with_a_participant_role_and_becomes_the_default_contact(): void
    {
        $this->contacts()->call('startEdit', 'contact')
            ->set('contact.phone', '+998 90 111 22 33')->set('contact.name', 'Akmal Karimov')->set('contact.contact_role', 'supply')
            ->call('addContact')->assertHasNoErrors();

        $user = User::where('phone', '998901112233')->sole();
        $this->assertNull($user->phone_verified_at);
        $this->assertTrue($user->hasRole('customer'));
        $this->assertSame($user->id, $this->company->fresh()->default_contact_user_id);
        $this->assertSame('supply', CompanyUser::where('user_id', $user->id)->sole()->contact_role->value);
        $this->assertSame(DocumentHistoryEvent::ContactAdded, $this->company->statusHistory()->sole()->event);
    }

    public function test_a_known_phone_links_the_same_person_and_staff_numbers_are_refused(): void
    {
        $other = Company::factory()->create(['legal_name' => 'Oila Supermarket']);
        $person = User::factory()->create(['name' => 'Malika', 'phone' => '998935556677']);
        CompanyUser::create(['company_id' => $other->id, 'user_id' => $person->id, 'status' => 'active']);

        $this->contacts()->call('startEdit', 'contact')->set('contact.phone', '93 555 66 77')
            ->assertSee('data-lookup="person"', false)->assertSee('Oila Supermarket')
            ->call('addContact')->assertHasNoErrors();
        $this->assertSame(1, User::where('phone', '998935556677')->count());
        $this->assertSame(2, CompanyUser::where('user_id', $person->id)->count());
        $this->assertTrue(CompanyUser::where('user_id', $person->id)->where('company_id', $other->id)->sole()->is_primary, 'the first company stays primary');

        $staff = User::factory()->create(['phone' => '998977778899'])->assignRole('operator');
        $this->contacts()->call('startEdit', 'contact')->set('contact.phone', '97 777 88 99')->set('contact.name', 'X')
            ->assertSee('data-lookup="staff"', false)->call('addContact')->assertHasErrors('contact.phone');
        $this->assertSame(0, CompanyUser::where('user_id', $staff->id)->count());

        $this->contacts()->call('startEdit', 'contact')->set('contact.phone', '93 555 66 77')->assertSee('data-lookup="here"', false)
            ->call('addContact')->assertHasErrors('contact.phone');
    }

    public function test_edit_person_changes_every_company_but_a_telegram_verified_phone_stays(): void
    {
        $person = User::factory()->create(['name' => 'Old', 'phone' => '998901112233', 'phone_verified_at' => now()]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => 'active']);

        $this->contacts()->call('startEdit', 'person', $person->id)
            ->set('person.name', 'Yangi Ism')->set('person.phone', '998909999999')->set('person.position', 'Direktor')->set('person.contact_role', 'owner')
            ->call('savePerson')->assertHasNoErrors();

        $person->refresh();
        $this->assertSame('Yangi Ism', $person->name);
        $this->assertSame('998901112233', $person->phone, 'verified phone is the sign-in number');
        $link = CompanyUser::where('user_id', $person->id)->sole();
        $this->assertSame(['owner', 'Direktor'], [$link->contact_role->value, $link->position]);
    }

    public function test_detaching_the_default_contact_requires_a_new_default_and_keeps_the_user(): void
    {
        [$first, $second] = User::factory()->count(2)->create();
        foreach ([$first, $second] as $user) {
            CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'status' => 'active']);
        }
        $this->company->makeDefaultContact($first);

        $card = $this->contacts();
        $this->assertSame(__('companies.contacts.errors.new_default_required'), $card->instance()->detachContact($first->id, null, app(CompanyContacts::class)));

        $card->call('detachContact', $first->id, (string) $second->id);
        $this->assertSame($second->id, $this->company->fresh()->default_contact_user_id);
        $this->assertNotNull(User::find($first->id));
        $this->assertFalse(CompanyUser::where('user_id', $first->id)->exists());

        // The last contact: no default left.
        $this->contacts()->call('detachContact', $second->id, null);
        $this->assertNull($this->company->fresh()->default_contact_user_id);
        $this->assertSame(2, $this->company->statusHistory()->where('event', DocumentHistoryEvent::ContactDetached)->count());
    }

    public function test_make_primary_company_and_default_contact_go_through_the_model_rules(): void
    {
        $other = Company::factory()->create();
        $person = User::factory()->create();
        CompanyUser::create(['company_id' => $other->id, 'user_id' => $person->id, 'status' => 'active']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => 'active']);

        $this->contacts()->call('makePrimaryCompany', $person->id);
        $this->assertTrue(CompanyUser::where('user_id', $person->id)->where('company_id', $this->company->id)->sole()->is_primary);
        $this->assertFalse(CompanyUser::where('user_id', $person->id)->where('company_id', $other->id)->sole()->is_primary);

        $this->contacts()->call('makeDefaultContact', $person->id);
        $this->assertSame($person->id, $this->company->fresh()->default_contact_user_id);
    }

    public function test_contacts_follow_the_edit_scope(): void
    {
        $other = User::factory()->create()->assignRole('sales-manager');
        $person = User::factory()->create();
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $person->id, 'status' => 'active']);

        $this->contacts($other)->assertDontSee('data-action="add-contact"', false)->call('startEdit', 'contact')->assertForbidden();
        $this->contacts($other)->call('detachContact', $person->id, null)->assertForbidden();
        $this->contacts(User::factory()->create()->assignRole('finance'))->call('startEdit', 'contact')->assertForbidden();
        $this->contacts(User::factory()->create()->assignRole('operator'))->call('startEdit', 'contact')->assertSet('editing', 'contact');
    }
}
