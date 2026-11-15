<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\Offer;
use App\Models\Product;
use App\Services\Pricing\PriceResolver;
use App\Services\Pricing\SaasCalculator;
use App\Services\Shop\Catalog;
use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;

/**
 * A few realistic storefront requests (S4), sent through the real QuoteList + QuoteRequest services so matching,
 * the lead, the website registration and the draft offers are exactly what a visitor would create:
 * 1. a known client (STIR of an approved company with a manager) → draft with that manager;
 * 2. an unknown visitor without a STIR → pending company + lead + website registration (unassigned queue);
 * 3. a new person typing an approved client's STIR → draft on that client + a pending contact link to confirm;
 * 4. an unknown company with a STIR, delivery to Samarkand, Telegram preferred.
 * Runs after SampleDataSeeder; skipped when website offers already exist.
 */
class WebsiteRequestSeeder extends Seeder
{
    public function run(): void
    {
        if (Offer::query()->fromWebsite()->where('status', 'draft')->whereNotNull('requester_user_id')->exists()) {
            return;
        }

        $products = Product::with('category.parent')->where('status', ProductStatus::Active)->orderBy('id')->get()
            ->filter(fn (Product $product): bool => Catalog::isVisible($product) && $product->saas_pricing === null)
            ->values();
        $known = Company::where('registration_status', RegistrationStatus::Approved)->where('is_client', true)
            ->whereNotNull('tax_id')->whereNotNull('manager_id')->orderBy('id')->get();

        if ($products->count() < 6 || $known->count() < 2) {
            return;
        }

        // DatabaseSeeder runs without model events; the contact-link hooks (primary company) need them here.
        $dispatcher = Model::getEventDispatcher();
        Model::setEventDispatcher(app('events'));

        try {
            $requests = [
                [[0, 3], [1, 10]], ['name' => 'Rustam Aliyev', 'phone' => '+998 90 311 22 41', 'stir' => $known[0]->tax_id, 'delivery' => 'pickup', 'contact_preference' => 'phone', 'note' => 'Hisob-faktura kerak.'], 'uz', '84.54.70.11',
                [[2, 2], [3, 1]], ['name' => 'Sardor Tojiboyev', 'phone' => '+998 93 512 07 18', 'company_name' => 'Chilonzor Market MChJ', 'delivery' => 'address', 'region' => 'tashkent_city', 'address' => 'Chilonzor tumani, 9-kvartal, 14-uy', 'contact_preference' => 'phone'], 'uz', '213.230.88.4',
                [[4, 5]], ['name' => 'Ирина Ким', 'phone' => '+998 97 744 19 03', 'stir' => $known[1]->tax_id, 'delivery' => 'agree', 'contact_preference' => 'telegram', 'note' => 'Нужно до конца месяца.'], 'ru', '95.214.10.77',
                [[5, 20], [0, 1]], ['name' => 'Bekzod Hamroyev', 'phone' => '+998 91 220 64 50', 'company_name' => 'Samarqand Savdo Plus MChJ', 'stir' => '309112457', 'delivery' => 'address', 'region' => 'samarkand', 'address' => 'Samarqand sh., Rudakiy koʻchasi, 120', 'contact_preference' => 'telegram'], 'uz', '185.139.137.9',
            ];

            foreach (array_chunk($requests, 4) as [$lines, $input, $locale, $ip]) {
                $session = new Store('website-seed', new ArraySessionHandler(10));
                $quoteList = new QuoteList($session, app(PriceResolver::class), app(SaasCalculator::class));

                foreach ($lines as [$index, $qty]) {
                    $quoteList->add($products[$index]->id, $qty);
                }

                app()->instance(QuoteList::class, $quoteList);
                app()->forgetInstance(QuoteRequest::class);
                app(QuoteRequest::class)->submit($input + ['consent' => true], $ip, $locale);
            }
        } finally {
            app()->forgetInstance(QuoteList::class);
            Model::setEventDispatcher($dispatcher ?? app('events'));

            if ($dispatcher === null) {
                Model::unsetEventDispatcher();
            }
        }
    }
}
