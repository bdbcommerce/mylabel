<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Every environment seeds the same data (user 2026-11-29: "Demo data, new passwords"): roles, the admin, website
 * pages and the demo clients, products, documents and staff. Outside local / testing the credentials come from
 * SEED_PASSWORD and SEED_ADMIN_* (config/seeding.php) and are checked before anything is written; no seeded login is
 * left with "password". The dev auto-login (CRM_DEV_AUTOLOGIN) stays local-only and is not touched here.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        SeedCredentials::assertReady();
        SeedCredentials::assertAdminEmailUsable();
        SeedCredentials::assertFakerAvailable();
        // The password sweep only touches users this run creates (QA 2026-11-29).
        $lastUserBefore = (int) User::query()->max('id');

        $this->call(RolePermissionSeeder::class);
        $this->call(AdminSeeder::class);
        $this->call(WebsitePageSeeder::class);

        $this->call(DevStaffSeeder::class);
        $this->call(SampleDataSeeder::class);
        $this->call(InvestmentSeeder::class);
        $this->call(EDocumentSeeder::class);
        $this->call(WebsiteRequestSeeder::class);
        $this->call(ProductImageSeeder::class);
        $this->call(WebsiteContentSeeder::class);

        SeedCredentials::replaceDefaultPasswords($lastUserBefore);
    }
}
