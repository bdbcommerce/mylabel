<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * The seeded admin (user 2026-11-29): SEED_ADMIN_NAME / _EMAIL / _PASSWORD through config/seeding.php; local and
 * testing fall back to Test User / test@example.com / "password". It creates a new user, or updates a user who is
 * already an admin (name, password), and nothing else: an e-mail that belongs to a customer / supplier contact or to
 * another staff member is refused before anything is written (QA 2026-11-29). Runs after RolePermissionSeeder in
 * DatabaseSeeder, or alone: php artisan db:seed --class=AdminSeeder --force.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        SeedCredentials::assertReady(staff: false, admin: true);

        if (! Role::query()->where('name', 'admin')->where('guard_name', 'web')->exists()) {
            throw new RuntimeException('Seeding refused, nothing was written: the admin role does not exist yet. Run php artisan db:seed --class=RolePermissionSeeder --force first.');
        }

        SeedCredentials::assertAdminEmailUsable();
        $credentials = SeedCredentials::admin();
        $existing = User::query()->where('email', $credentials['email'])->first();

        DB::transaction(function () use ($existing, $credentials): void {
            $admin = $existing ?? new User(['email' => $credentials['email']]);
            $admin->forceFill([
                'email' => $credentials['email'],
                'name' => $credentials['name'],
                'password' => Hash::make($credentials['password']),
                'email_verified_at' => $admin->email_verified_at ?? now(),
            ])->save();

            if (! $admin->hasRole('admin')) {
                $admin->assignRole('admin');
            }
        });
    }
}
