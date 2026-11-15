<?php

namespace Tests\Feature\CustomerLink;

use App\Enums\ContactRole;
use App\Models\Company;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Settings\CompanyDetails;
use Database\Seeders\RolePermissionSeeder;

/**
 * A client with a default contact, a product, a default template with complete uz/ru/en texts, our company
 * details, and a manager with a work phone. Call setUpCustomerLink() from setUp() (after parent::setUp()).
 */
trait CustomerLinkFixtures
{
    protected User $operator;

    protected User $manager;

    protected User $contact;

    protected Company $company;

    protected Product $product;

    protected OfferTemplate $template;

    protected function setUpCustomerLink(): void
    {
        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->operator = User::factory()->create(['name' => 'Olga Operator'])->assignRole('operator');
        $this->manager = User::factory()->create(['name' => 'Aziza Karimova', 'email' => 'aziza@mylabel.test'])->assignRole('sales-manager');
        $this->manager->forceFill(['work_phone' => '998901234567', 'phone' => '998977777777'])->save();

        $this->company = Company::factory()->managedBy($this->manager)->create(['legal_name' => '"SAMARQAND AGRO INVEST" MChJ', 'tax_id' => '307654321']);
        $this->contact = User::factory()->create(['name' => 'Dilshod Rahimov', 'locale' => 'ru'])->assignRole('customer');
        $this->company->contacts()->attach($this->contact->id, ['contact_role' => ContactRole::Supply->value, 'position' => 'Taʼminot boʻyicha menejer']);
        $this->company->makeDefaultContact($this->contact);

        $this->product = Product::factory()->create(['sku' => 'HP-CF259A', 'name' => 'Картридж HP 59A (CF259A), оригинальный', 'base_price' => 1_290_000, 'vat_rate' => 12]);
        $this->template = OfferTemplate::factory()->asDefault()->create(['name' => 'Standart']);

        CompanyDetails::save([
            'legal_name' => '"MYLABEL TRADE" MChJ',
            'address' => 'Toshkent sh., Chilonzor tumani, Bunyodkor koʻchasi, 12-uy',
            'tax_id' => '305123456',
            'bank_name' => '"Kapitalbank" ATB',
            'bank_account' => '20208000905123456001',
            'bank_mfo' => '01158',
            'phone' => '998712004545',
            'email' => 'sales@mylabel.uz',
            'director_name' => 'Rustam Aliyev',
        ]);
    }

    protected function draftOffer(array $header = []): Offer
    {
        return app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id, ...$header], [
            ['product_id' => $this->product->id, 'qty' => 10, 'discount_pct' => 5],
        ]);
    }

    protected function sentOffer(array $header = []): Offer
    {
        return app(OfferWorkflow::class)->send($this->draftOffer($header), $this->operator)->fresh();
    }

    protected function linkUrl(Offer $offer, string $suffix = ''): string
    {
        return '/offer/'.$offer->publicSlug().$suffix;
    }
}
