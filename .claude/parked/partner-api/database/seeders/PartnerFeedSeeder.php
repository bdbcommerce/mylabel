<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Models\Company;
use App\Models\PartnerFeed;
use App\Models\Product;
use App\Models\User;
use App\Services\PartnerApi\PartnerFeedGenerator;
use Illuminate\Database\Seeder;

/**
 * Partner price API demo data (2026-10-29; local only, after SampleDataSeeder): two client companies with a product
 * list and a generated file; the first also gets a token, printed once to the console so the endpoint can be tried
 * (`curl -H "Authorization: Bearer <token>" {APP_URL}/api/v1/partner/products`). Kept apart from SampleDataSeeder
 * so the catalog seeding can change independently. A no-op once any partner exists.
 */
class PartnerFeedSeeder extends Seeder
{
    public function run(PartnerFeedGenerator $generator): void
    {
        if (PartnerFeed::query()->exists()) {
            return;
        }

        $companies = Company::query()->activeClient()->whereNotNull('manager_id')->orderBy('id')->limit(2)->get();
        $products = Product::query()->where('status', ProductStatus::Active)->orderBy('id')->get();

        if ($companies->isEmpty() || $products->isEmpty()) {
            return;
        }

        $admin = User::role('admin')->orderBy('id')->first();

        foreach ($companies as $index => $company) {
            $feed = PartnerFeed::create(['company_id' => $company->id, 'created_by' => $admin?->id]);

            foreach ($products->slice($index * 5, 10) as $product) {
                $feed->feedProducts()->create(['product_id' => $product->id, 'added_by' => $admin?->id]);
            }

            $generator->generate($feed);

            if ($index === 0) {
                $token = $feed->issueToken($admin);
                $this->command?->info("Partner API demo token for {$company->displayName()}: {$token}");
            }
        }
    }
}
