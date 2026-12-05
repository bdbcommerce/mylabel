<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Production seeds base data only (user 2026-12-05, replaces the 2026-11-29 "same demo data everywhere" rule):
 *  - every environment: roles and permissions, the admin (SEED_ADMIN_*), the shop pages, the base data
 *    (BaseDataSeeder: categories, spec attributes, brands, number settings, the standard offer template) and the
 *    website slides and posts (WebsiteContentSeeder, kept in production by the user's choice);
 *  - local / testing only (SeedCredentials::allowsDefaults()): the demo staff, clients, products, documents and the
 *    rest of the demo, built with factories (fakerphp/faker, a dev dependency).
 * The production path uses no Faker and needs only SEED_ADMIN_*, checked before anything is written. The dev
 * auto-login (CRM_DEV_AUTOLOGIN) stays local-only and is not touched here.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $demo = SeedCredentials::seedsDemoData();

        SeedCredentials::assertReady(staff: $demo);
        SeedCredentials::assertAdminEmailUsable();

        if ($demo) {
            SeedCredentials::assertFakerAvailable();
        }

        // The password sweep only touches users this run creates (QA 2026-11-29).
        $lastUserBefore = (int) User::query()->max('id');

        $this->call(RolePermissionSeeder::class);
        $this->call(AdminSeeder::class);
        $this->call(WebsitePageSeeder::class);
        $this->call(BaseDataSeeder::class);

        if ($demo) {
            $this->call(DevStaffSeeder::class);
            $this->call(SampleDataSeeder::class);
            $this->call(InvestmentSeeder::class);
            $this->call(EDocumentSeeder::class);
            $this->call(WebsiteRequestSeeder::class);
            $this->call(ProductImageSeeder::class);
        }

        $this->call(WebsiteContentSeeder::class);

        SeedCredentials::replaceDefaultPasswords($lastUserBefore);
    }
}
