<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Local-only: one staff user per non-admin staff role ({role}@example.com /
 * "password"), so the dev role switcher in the CRM topbar has someone to
 * log in as. Safe to re-run.
 */
class DevStaffSeeder extends Seeder
{
    public function run(): void
    {
        foreach (array_diff(config('crm.staff_roles'), ['admin']) as $role) {
            User::firstOrCreate(
                ['email' => "{$role}@example.com"],
                ['name' => 'Dev '.ucfirst($role), 'password' => Hash::make('password'), 'email_verified_at' => now()],
            )->syncRoles([$role]);
        }
    }
}
