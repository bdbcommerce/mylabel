<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * User 2026-11-29 ("Demo data, new passwords"; "add admin credentials in env"): every environment seeds the same
 * data; outside local / testing SEED_PASSWORD and SEED_ADMIN_* (config/seeding.php) must be strong, are checked before
 * anything is written, and no seeded login keeps "password". Local / testing keep today's defaults.
 */
class SeedingCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private const STAFF_PASSWORD = 'Demo-Staff-2026-xyz';

    private const ADMIN_PASSWORD = 'Admin-Secret-2026-abc';

    private function production(array $seeding = []): void
    {
        $this->app['env'] = 'production';
        config(['seeding' => array_replace_recursive(config('seeding'), $seeding)]);
    }

    /**
     * Run a seeder directly (db:seed would ask for confirmation in production).
     */
    private function runSeeder(string $class): void
    {
        $this->app->make($class)->setContainer($this->app)->__invoke();
    }

    private function strongAdmin(): array
    {
        return ['admin' => ['name' => 'Bosh Admin', 'email' => 'boss@mylabel.uz', 'password' => self::ADMIN_PASSWORD]];
    }

    public function test_production_without_passwords_refuses_and_writes_nothing(): void
    {
        $this->production(['password' => '', 'admin' => ['email' => '', 'password' => '']]);

        try {
            $this->runSeeder(DatabaseSeeder::class);
            $this->fail('The seeder should refuse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SEED_PASSWORD', $exception->getMessage());
            $this->assertStringContainsString('SEED_ADMIN_EMAIL', $exception->getMessage());
            $this->assertStringContainsString('SEED_ADMIN_PASSWORD', $exception->getMessage());
        }

        $this->assertSame(0, User::query()->count());
        $this->assertDatabaseCount('roles', 0);
    }

    public function test_weak_values_are_refused_and_never_echoed(): void
    {
        foreach (['password', 'PASSWORD', 'short-pass'] as $weak) {
            $this->production(['password' => $weak] + $this->strongAdmin());

            try {
                $this->runSeeder(DatabaseSeeder::class);
                $this->fail("'{$weak}' should be refused.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('SEED_PASSWORD', $exception->getMessage());
                // The value itself is never put in the message.
                $this->assertStringNotContainsString('short-pass', $exception->getMessage());
            }
        }

        $this->production(['password' => self::STAFF_PASSWORD, 'admin' => ['email' => 'boss@mylabel.uz', 'password' => 'password']]);
        $this->expectExceptionMessage('SEED_ADMIN_PASSWORD');
        $this->runSeeder(DatabaseSeeder::class);
    }

    public function test_admin_seeder_runs_alone_idempotently_and_needs_the_roles_first(): void
    {
        $this->production($this->strongAdmin());

        try {
            $this->runSeeder(AdminSeeder::class);
            $this->fail('Without the admin role it should refuse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('RolePermissionSeeder', $exception->getMessage());
        }
        $this->assertSame(0, User::query()->count());

        $this->runSeeder(RolePermissionSeeder::class);
        $this->artisan('db:seed', ['--class' => AdminSeeder::class, '--force' => true])->assertSuccessful();
        config(['seeding.admin.name' => 'Yangi nom']);
        $this->runSeeder(AdminSeeder::class);

        $admin = User::query()->where('email', 'boss@mylabel.uz')->sole();
        $this->assertSame('Yangi nom', $admin->name);
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $admin->password));
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertSame(0, User::query()->where('email', 'test@example.com')->count());
    }

    public function test_production_seeds_the_demo_data_with_the_env_passwords_only(): void
    {
        Storage::fake('public');
        $this->production(['password' => self::STAFF_PASSWORD] + $this->strongAdmin());
        // QA 2026-11-29: a user who existed before the run is never touched by the password sweep.
        $existing = User::factory()->create(['email' => 'real.person@mylabel.uz', 'password' => Hash::make('password')]);

        $this->runSeeder(DatabaseSeeder::class);

        $this->assertTrue(Hash::check('password', $existing->fresh()->password));

        $admin = User::query()->where('email', 'boss@mylabel.uz')->sole();
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $admin->password));
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertSame(0, User::query()->where('email', 'test@example.com')->count());

        // The same demo staff as local, on the seed password.
        foreach (['sales-manager@example.com', 'operator@example.com', 'sales-manager-2@example.com'] as $email) {
            $this->assertTrue(Hash::check(self::STAFF_PASSWORD, User::query()->where('email', $email)->sole()->password), $email);
        }

        $this->assertGreaterThan(20, User::query()->count());
        $this->assertSame([], User::query()->whereKeyNot($existing->id)->get()->filter(fn (User $user): bool => Hash::check('password', (string) $user->password))->pluck('email')->all());
    }

    public function test_local_and_testing_keep_the_defaults(): void
    {
        $this->seed([RolePermissionSeeder::class, AdminSeeder::class]);

        $admin = User::query()->where('email', 'test@example.com')->sole();
        $this->assertSame('Test User', $admin->name);
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertSame('test@example.com', config('crm.dev_user_email'));
    }

    /**
     * QA 2026-11-29: the admin e-mail of a customer contact is refused before any write; the contact stays as it was.
     */
    public function test_admin_email_of_a_customer_contact_is_refused_and_the_row_is_unchanged(): void
    {
        $this->runSeeder(RolePermissionSeeder::class);
        $contact = User::factory()->create(['name' => 'Dilshod Rahimov', 'email' => 'boss@mylabel.uz', 'password' => Hash::make('contact-own-pass')])->assignRole('customer');
        $this->production(['password' => self::STAFF_PASSWORD] + $this->strongAdmin());

        foreach ([AdminSeeder::class, DatabaseSeeder::class] as $seeder) {
            try {
                $this->runSeeder($seeder);
                $this->fail("{$seeder} should refuse.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('role: customer', $exception->getMessage());
            }
        }

        $contact->refresh();
        $this->assertSame('Dilshod Rahimov', $contact->name);
        $this->assertTrue(Hash::check('contact-own-pass', $contact->password));
        $this->assertFalse($contact->hasRole('admin'));
        $this->assertSame(1, User::query()->count());
    }

    public function test_admin_email_of_a_non_admin_staff_user_is_refused_and_an_existing_admin_is_updated(): void
    {
        $this->runSeeder(RolePermissionSeeder::class);
        $operator = User::factory()->create(['email' => 'boss@mylabel.uz', 'password' => Hash::make('operator-own-pass')])->assignRole('operator');
        $this->production($this->strongAdmin());

        try {
            $this->runSeeder(AdminSeeder::class);
            $this->fail('A non-admin staff user must not be promoted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('role: operator', $exception->getMessage());
        }
        $this->assertTrue(Hash::check('operator-own-pass', $operator->fresh()->password));
        $this->assertFalse($operator->fresh()->hasRole('admin'));

        $operator->syncRoles(['admin']);
        $this->runSeeder(AdminSeeder::class);
        $admin = $operator->fresh();
        $this->assertSame('Bosh Admin', $admin->name);
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $admin->password));
        $this->assertSame(1, User::query()->count());
    }
}
