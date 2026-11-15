<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Clients\Show;
use App\Models\Company;
use App\Models\User;
use App\Services\Companies\CompanyContacts;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA retest S8 (2026-11-06): the contacts tab's ⋮ menu items must not carry uncompiled Blade (`@js(...)` passed as a
 * component attribute stays literal, so "Make default contact" throws a JS syntax error and does nothing).
 */
class S8QaRetestTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_contacts_menu_renders_no_raw_blade_directives(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $manager = User::factory()->create()->assignRole('sales-manager');
        $company = Company::factory()->managedBy($manager)->create();
        $contacts = app(CompanyContacts::class);
        $contacts->add($company, $manager, ['phone' => '+998 90 111 22 33', 'name' => 'Birinchi Kontakt', 'contact_role' => 'other']);
        $contacts->add($company, $manager, ['phone' => '+998 90 111 22 44', 'name' => 'Ikkinchi Kontakt', 'contact_role' => 'other']);

        Livewire::actingAs($manager)->test(Show::class, ['company' => $company])->call('setTab', 'contacts')
            ->assertSee('data-action="make-default"', false)
            ->assertDontSee('@js(', false);
    }
}
