<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContactPrimaryCompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_contacts_first_company_becomes_primary_and_later_ones_do_not(): void
    {
        $contact = User::factory()->create();
        [$first, $second] = Company::factory()->count(2)->create();

        $contact->companies()->attach($first->id);
        $contact->companies()->attach($second->id);

        $this->assertSame([$first->id], $this->primaryCompanyIds($contact));
    }

    public function test_make_primary_company_moves_the_flag_and_leaves_exactly_one(): void
    {
        $contact = User::factory()->create();
        [$first, $second] = Company::factory()->count(2)->create();
        $contact->companies()->attach([$first->id, $second->id]);

        $contact->makePrimaryCompany($second);

        $this->assertSame([$second->id], $this->primaryCompanyIds($contact));
    }

    public function test_make_primary_company_attaches_a_company_the_contact_is_not_linked_to_yet(): void
    {
        $contact = User::factory()->create();
        $current = Company::factory()->create();
        $new = Company::factory()->create();
        $contact->companies()->attach($current->id);

        $contact->makePrimaryCompany($new);

        $this->assertCount(2, $contact->companies);
        $this->assertSame([$new->id], $this->primaryCompanyIds($contact));
    }

    public function test_the_database_rejects_a_second_primary_company_for_the_same_contact(): void
    {
        $contact = User::factory()->create();
        [$first, $second] = Company::factory()->count(2)->create();
        $contact->companies()->attach($first->id, ['is_primary' => true]);
        $contact->companies()->attach($second->id);

        $this->expectException(QueryException::class);

        DB::table('company_user')->where('user_id', $contact->id)->where('company_id', $second->id)->update(['is_primary' => true]);
    }

    public function test_several_contacts_can_share_the_same_primary_company(): void
    {
        $company = Company::factory()->create();
        $contacts = User::factory()->count(2)->create();

        $contacts->each(fn (User $contact) => $contact->companies()->attach($company->id, ['is_primary' => true]));

        $this->assertSame(2, CompanyUser::where('company_id', $company->id)->where('is_primary', true)->count());
    }

    public function test_detaching_the_primary_company_promotes_the_oldest_remaining_link(): void
    {
        $contact = User::factory()->create();
        [$first, $second, $third] = Company::factory()->count(3)->create();
        $contact->companies()->attach([$first->id, $second->id, $third->id]);

        $contact->companies()->detach($first->id);

        $this->assertSame([$second->id], $this->primaryCompanyIds($contact));
    }

    /**
     * @return list<int>
     */
    private function primaryCompanyIds(User $contact): array
    {
        return CompanyUser::where('user_id', $contact->id)->where('is_primary', true)->pluck('company_id')->all();
    }
}
