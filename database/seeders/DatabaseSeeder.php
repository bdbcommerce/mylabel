<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(RolePermissionSeeder::class);
        $this->call(WebsitePageSeeder::class);

        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ])->assignRole('admin');

        if (app()->environment('local')) {
            $this->call(DevStaffSeeder::class);
            $this->call(SampleDataSeeder::class);
            $this->call(InvestmentSeeder::class);
            $this->call(EDocumentSeeder::class);
            $this->call(WebsiteRequestSeeder::class);
            $this->call(ProductImageSeeder::class);
            $this->call(WebsiteContentSeeder::class);
        }
    }
}
