<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * One staff user per non-admin staff role ({role}@example.com), so the dev role switcher in the CRM topbar has
 * someone to log in as and SampleDataSeeder has its staff. Password: SEED_PASSWORD ("password" when empty,
 * SeedCredentials). Demo data: DatabaseSeeder runs it in local / testing only (user 2026-12-05). Safe to re-run.
 */
class DevStaffSeeder extends Seeder
{
    public function run(): void
    {
        foreach (array_diff(config('crm.staff_roles'), ['admin']) as $role) {
            User::firstOrCreate(
                ['email' => "{$role}@example.com"],
                ['name' => 'Dev '.ucfirst($role), 'password' => SeedCredentials::hash(), 'email_verified_at' => now()],
            )->syncRoles([$role]);
        }
    }
}
