<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Auth\Login;
use App\Models\User;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DevLoginHintsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed([RolePermissionSeeder::class, DevStaffSeeder::class]);

        User::factory()->create(['email' => 'test@example.com'])->assignRole('admin');
    }

    public function test_local_login_page_lists_the_seeded_staff_accounts(): void
    {
        $this->app->detectEnvironment(fn () => 'local');

        Livewire::test(Login::class)
            ->assertSee('test@example.com')
            ->assertSee('sales-manager@example.com')
            ->assertSee('purchase-manager@example.com')
            ->assertSee(Login::DEV_PASSWORD);
    }

    public function test_clicking_an_account_fills_the_password_form(): void
    {
        $this->app->detectEnvironment(fn () => 'local');

        Livewire::test(Login::class)
            ->call('useMethod', 'telegram')
            ->call('fillDevAccount', 'operator@example.com')
            ->assertSet('method', 'password')
            ->assertSet('email', 'operator@example.com')
            ->assertSet('password', Login::DEV_PASSWORD);
    }

    public function test_hints_never_render_outside_local(): void
    {
        foreach (['testing', 'production'] as $environment) {
            $this->app->detectEnvironment(fn () => $environment);

            Livewire::test(Login::class)
                ->assertDontSee('operator@example.com')
                ->call('fillDevAccount', 'operator@example.com')
                ->assertSet('email', '')
                ->assertSet('password', '');
        }
    }

    public function test_only_seeded_dev_accounts_can_be_filled(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        User::factory()->create(['email' => 'real.person@company.uz']);

        Livewire::test(Login::class)
            ->assertDontSee('real.person@company.uz')
            ->call('fillDevAccount', 'real.person@company.uz')
            ->assertSet('email', '');
    }

    public function test_sample_data_customer_and_supplier_contacts_are_never_listed(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->seed(SampleDataSeeder::class);

        // Telegram-registered participants have no email (they sign in through the bot), so only emailed ones can leak here.
        $participants = User::role(['customer', 'supplier'])->whereNotNull('email')->get();
        $this->assertNotEmpty($participants);

        $component = Livewire::test(Login::class);

        $this->assertSame(
            collect(config('crm.staff_roles'))->count(),
            $component->instance()->devAccounts->count(),
        );

        foreach ($participants as $participant) {
            $component->assertDontSee($participant->email)
                ->call('fillDevAccount', $participant->email)
                ->assertSet('email', '')
                ->assertSet('password', '');
        }
    }
}
