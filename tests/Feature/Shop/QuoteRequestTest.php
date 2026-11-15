<?php

namespace Tests\Feature\Shop;

use App\Enums\CompanyStatus;
use App\Enums\ContactPreference;
use App\Enums\ContactStatus;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\OfferDeliveryChoice;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\PriceSource;
use App\Enums\RegistrationSource;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Enums\UzRegion;
use App\Jobs\NotifyStaffOfWebsiteRequest;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteRequest;
use App\Services\Shop\QuoteRequestResult;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Request details" → a numbered draft Offer (S4, user 2026-10-31 + follow-ups): spam guards, validation, company and
 * contact matching, the lead + website registration of an unknown visitor, the offer's fields and the staff notice.
 */
class QuoteRequestTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $client;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Queue::fake();
        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->product = Product::factory()->create(['base_price' => 100_000, 'vat_rate' => 12]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Aziz Karimov',
            'phone' => '+998 90 123 45 67',
            'company_name' => 'Yangi Savdo MChJ',
            'stir' => '',
            'delivery' => 'pickup',
            'contact_preference' => 'phone',
            'note' => 'Iltimos, tezroq.',
            'consent' => true,
            'website' => '',
        ], $overrides);
    }

    private function submit(array $overrides = [], string $ip = '10.0.0.1', string $locale = 'uz'): QuoteRequestResult
    {
        if (app(QuoteList::class)->isEmpty()) {
            app(QuoteList::class)->add($this->product->id, 2);
        }

        return app(QuoteRequest::class)->submit($this->input($overrides), $ip, $locale);
    }

    /**
     * @return array<string, string>
     */
    private function errorsOf(callable $callback): array
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return array_map(fn (array $messages): string => $messages[0], $exception->errors());
        }

        $this->fail('Expected a validation error.');
    }

    public function test_an_unknown_visitor_creates_a_pending_company_lead_registration_contact_and_a_draft(): void
    {
        $result = $this->submit();

        $company = Company::sole();
        $this->assertSame(RegistrationStatus::Pending, $company->registration_status);
        $this->assertSame(['Yangi Savdo MChJ', null, true, null], [$company->legal_name, $company->tax_id, $company->is_client, $company->manager_id]);

        $user = User::where('phone', '998901234567')->sole();
        $this->assertSame(['Aziz Karimov', null, null], [$user->name, $user->email, $user->phone_verified_at]);
        $this->assertSame([], $user->getRoleNames()->all());
        $link = CompanyUser::where('user_id', $user->id)->sole();
        $this->assertSame([ContactStatus::Pending, true], [$link->status, $link->is_primary]);

        $lead = Lead::sole();
        $this->assertSame([LeadSource::Site, LeadStatus::New, '998901234567', null], [$lead->source, $lead->status, $lead->contact_phone, $lead->manager_id]);

        $registration = CompanyRegistration::sole();
        $this->assertSame([RegistrationSource::Website, $lead->id, $user->id, $company->id, null, RegistrationStatus::Pending], [$registration->source, $registration->lead_id, $registration->user_id, $registration->company_id, $registration->tax_id, $registration->status]);
        $this->assertSame('no_stir', $registration->stir_lookup['status']);
        $this->assertSame(['buyer'], $registration->company_types);

        $offer = Offer::sole();
        $this->assertSame($result->offerNumber, $offer->number);
        $this->assertStringStartsWith('OFR-', $offer->number);
        $this->assertSame([OfferStatus::Draft, OfferSource::Website, null, null, $user->id, $user->id], [$offer->status, $offer->source, $offer->manager_id, $offer->created_by, $offer->contact_user_id, $offer->requester_user_id]);
        $this->assertSame($this->client->id, $offer->price_type_id);
        $this->assertSame(today()->addDays(14)->toDateString(), $offer->valid_until->toDateString());
        $this->assertSame([OfferDeliveryChoice::Pickup, null, null, ContactPreference::Phone, 'Iltimos, tezroq.'], [$offer->delivery_choice, $offer->delivery_region, $offer->delivery_address, $offer->contact_preference, $offer->customer_notes]);
        $this->assertStringContainsString('IP 10.0.0.1', (string) $offer->notes);
        $this->assertSame(StatusChangeSource::Storefront, $offer->statusHistory()->sole()->source);
        $this->assertSame([200_000, 1, 0], [$result->total, $result->lineCount, $result->priceNeededCount]);
        $this->assertSame('200000.00', (string) $offer->total);

        Queue::assertPushed(NotifyStaffOfWebsiteRequest::class, fn (NotifyStaffOfWebsiteRequest $job): bool => $job->offerId === $offer->id);
        $this->assertTrue(app(QuoteList::class)->isEmpty());
    }

    public function test_the_offer_takes_the_url_language_and_the_default_template(): void
    {
        $template = OfferTemplate::factory()->create(['is_default' => true, 'is_active' => true]);

        $this->submit([], '10.0.0.1', 'ru');

        $offer = Offer::sole();
        $this->assertSame(['ru', $template->id], [$offer->language, $offer->offer_template_id]);
        $this->assertSame('ru', User::where('phone', '998901234567')->value('locale'));
    }

    public function test_an_approved_company_matched_by_stir_gets_the_draft_with_its_manager_and_no_lead(): void
    {
        $manager = tap(User::factory()->create())->assignRole('sales-manager');
        $company = Company::factory()->managedBy($manager)->create(['tax_id' => '301234567', 'legal_name' => 'Real Client MChJ']);

        $this->submit(['stir' => '301 234 567', 'company_name' => 'Boshqa nom']);

        $offer = Offer::sole();
        $this->assertSame([$company->id, $manager->id], [$offer->company_id, $offer->manager_id]);
        $this->assertSame(0, Lead::count());
        $this->assertSame(0, CompanyRegistration::count());
        $this->assertSame('Real Client MChJ', $company->refresh()->legal_name);
    }

    public function test_a_new_person_on_a_matched_company_is_a_pending_contact_and_the_default_contact_receives_the_offer(): void
    {
        $company = Company::factory()->create(['tax_id' => '301234567']);
        $existing = User::factory()->create();
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $existing->id, 'status' => ContactStatus::Active]);
        $company->makeDefaultContact($existing);

        $this->submit(['stir' => '301234567']);

        $person = User::where('phone', '998901234567')->sole();
        $this->assertSame(ContactStatus::Pending, CompanyUser::where('company_id', $company->id)->where('user_id', $person->id)->sole()->status);
        $offer = Offer::sole();
        $this->assertSame([$existing->id, $person->id], [$offer->contact_user_id, $offer->requester_user_id]);
        $this->assertStringContainsString('Aziz Karimov', (string) $offer->notes);
        $this->assertFalse($company->contacts()->whereKey($person->id)->exists());
    }

    public function test_an_active_contact_matched_by_phone_gets_the_draft_on_their_primary_company(): void
    {
        $manager = tap(User::factory()->create())->assignRole('sales-manager');
        $company = Company::factory()->managedBy($manager)->create(['tax_id' => null]);
        $contact = User::factory()->create(['phone' => '998901234567', 'name' => 'Asl ism']);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $contact->id, 'status' => ContactStatus::Active]);

        $this->submit(['name' => 'Boshqa ism']);

        $offer = Offer::sole();
        $this->assertSame([$company->id, $manager->id, $contact->id, $contact->id], [$offer->company_id, $offer->manager_id, $offer->contact_user_id, $offer->requester_user_id]);
        $this->assertSame('Asl ism', $contact->refresh()->name);
        $this->assertSame(1, User::where('phone', '998901234567')->count());
        $this->assertSame(0, Lead::count());
    }

    public function test_a_phone_contact_typing_a_different_stir_starts_a_new_pending_company(): void
    {
        $company = Company::factory()->create(['tax_id' => '301234567']);
        $contact = User::factory()->create(['phone' => '998901234567']);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $contact->id, 'status' => ContactStatus::Active]);

        $this->submit(['stir' => '309999999']);

        $new = Company::where('tax_id', '309999999')->sole();
        $this->assertSame(RegistrationStatus::Pending, $new->registration_status);
        $link = CompanyUser::where('company_id', $new->id)->where('user_id', $contact->id)->sole();
        $this->assertSame([ContactStatus::Pending, false], [$link->status, $link->is_primary]);
        $this->assertSame($new->id, Offer::sole()->company_id);
    }

    public function test_a_second_request_while_pending_reuses_the_pending_company_contact_and_registration(): void
    {
        $this->submit(['stir' => '309111111']);
        app(QuoteList::class)->add($this->product->id);
        $this->submit(['stir' => '309111111']);

        $this->assertSame(1, Company::count());
        $this->assertSame(1, CompanyRegistration::count());
        $this->assertSame(1, Lead::count());
        $this->assertSame(1, User::where('phone', '998901234567')->count());
        $this->assertSame(2, Offer::where('company_id', Company::sole()->id)->count());

        // Same phone, no STIR: the person's pending primary company again.
        app(QuoteList::class)->add($this->product->id);
        $this->submit(['stir' => '', 'phone' => '901234567']);
        $this->assertSame(1, Company::count());
        $this->assertSame(3, Offer::count());
    }

    public function test_a_rejected_company_asking_again_is_reopened_with_a_new_registration(): void
    {
        $company = Company::factory()->pendingRegistration()->create(['tax_id' => '309222222', 'registration_status' => RegistrationStatus::Rejected]);

        $this->submit(['stir' => '309222222']);

        $this->assertSame(RegistrationStatus::Pending, $company->refresh()->registration_status);
        $this->assertSame(1, Company::count());
        $this->assertSame($company->id, CompanyRegistration::sole()->company_id);
        $this->assertSame($company->id, Offer::sole()->company_id);
    }

    public function test_a_staff_phone_is_never_attached_and_is_flagged(): void
    {
        $staff = tap(User::factory()->create(['phone' => '998901234567']))->assignRole('operator');

        $this->submit();

        $offer = Offer::sole();
        $this->assertNull($offer->contact_user_id);
        $this->assertNull($offer->requester_user_id);
        $this->assertSame(0, CompanyUser::where('user_id', $staff->id)->count());
        $this->assertStringContainsString('+998901234567', (string) $offer->notes);
        $this->assertNull(CompanyRegistration::sole()->user_id);
        $this->assertSame(['operator'], $staff->refresh()->getRoleNames()->all());
    }

    public function test_a_stir_shared_by_several_approved_companies_takes_the_oldest_and_says_so(): void
    {
        $oldest = Company::factory()->create(['tax_id' => '301234567']);
        Company::factory()->create(['tax_id' => '301234567']);

        $this->submit(['stir' => '301234567']);

        $offer = Offer::sole();
        $this->assertSame($oldest->id, $offer->company_id);
        $this->assertStringContainsString(__('website.request.note.stir_shared', ['count' => 2], 'uz'), (string) $offer->notes);
    }

    public function test_prices_are_always_the_client_price_even_for_a_client_with_an_agreement(): void
    {
        $dealer = PriceType::factory()->create(['code' => 'dealer']);
        $company = Company::factory()->create(['tax_id' => '301234567', 'price_type_id' => $dealer->id]);
        $agreement = PriceAgreement::factory()->create(['company_id' => $company->id, 'status' => 'active', 'valid_from' => today()->subDay(), 'valid_to' => today()->addYear()]);
        PriceAgreementItem::factory()->create(['price_agreement_id' => $agreement->id, 'product_id' => $this->product->id, 'price' => 1_000]);

        $this->submit(['stir' => '301234567']);

        $offer = Offer::sole();
        $this->assertSame([$this->client->id, null], [$offer->price_type_id, $offer->price_agreement_id]);
        $this->assertSame('100000.00', (string) $offer->items()->sole()->unit_price);
    }

    public function test_saas_price_needed_and_dropped_lines(): void
    {
        $saas = Product::factory()->saas()->create(['name' => 'VPS server']);
        $onRequest = Product::factory()->create(['base_price' => 0, 'name' => 'Narxsiz printer']);
        $gone = Product::factory()->create(['name' => 'Eski lenta']);
        $list = app(QuoteList::class);
        $list->addSaas($saas->id, ['vcpu' => 4, 'ram' => 8], 12);
        $list->add($onRequest->id, 3);
        $list->add($gone->id);
        $gone->delete();

        $result = $this->submit();

        $items = Offer::sole()->items;
        $this->assertCount(2, $items);
        $this->assertStringStartsWith('VPS server — ', $items[0]->name);
        $this->assertSame(['12.000', '342000.00', PriceSource::Manual], [(string) $items[0]->qty, (string) $items[0]->unit_price, $items[0]->price_source]);
        $this->assertSame(['3.000', '0.00', PriceSource::Base], [(string) $items[1]->qty, (string) $items[1]->unit_price, $items[1]->price_source]);
        $this->assertSame([4_104_000, 2, 1, ['Eski lenta']], [$result->total, $result->lineCount, $result->priceNeededCount, $result->dropped]);
    }

    public function test_delivery_to_an_address_needs_a_region_and_an_address(): void
    {
        $errors = $this->errorsOf(fn () => $this->submit(['delivery' => 'address']));
        $this->assertArrayHasKey('region', $errors);
        $this->assertArrayHasKey('address', $errors);

        $this->submit(['delivery' => 'address', 'region' => 'samarkand', 'address' => 'Rudakiy 120', 'contact_preference' => 'telegram']);

        $offer = Offer::sole();
        $this->assertSame([OfferDeliveryChoice::Address, UzRegion::Samarkand, 'Rudakiy 120', ContactPreference::Telegram], [$offer->delivery_choice, $offer->delivery_region, $offer->delivery_address, $offer->contact_preference]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidInputs(): array
    {
        return [
            'phone too short' => [['phone' => '+998 90 123 45'], 'phone'],
            'phone not Uzbek' => [['phone' => '+7 912 345 67 89'], 'phone'],
            'stir 10 digits' => [['stir' => '3012345678'], 'stir'],
            'stir letters' => [['stir' => '30123456A'], 'stir'],
            'no consent' => [['consent' => false], 'consent'],
            'no name' => [['name' => ' '], 'name'],
            'unknown delivery' => [['delivery' => 'drone'], 'delivery'],
            'unknown contact preference' => [['contact_preference' => 'email'], 'contact_preference'],
            'unknown region' => [['delivery' => 'address', 'region' => 'moscow', 'address' => 'x'], 'region'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_refused_and_nothing_is_saved(array $overrides, string $field): void
    {
        $this->assertArrayHasKey($field, $this->errorsOf(fn () => $this->submit($overrides)));
        $this->assertSame(0, Offer::count());
        $this->assertFalse(app(QuoteList::class)->isEmpty());
    }

    public function test_accepted_phone_and_stir_formats(): void
    {
        $this->submit(['phone' => '90 123-45-67', 'stir' => '12345678901234']);

        $this->assertSame('998901234567', Offer::sole()->requester->phone);
        $this->assertSame('12345678901234', Company::sole()->tax_id);
    }

    public function test_the_honeypot_gets_a_fake_success_and_nothing_is_saved(): void
    {
        $result = $this->submit(['website' => 'http://spam.example']);

        $this->assertMatchesRegularExpression('/^OFR-\d{4}-\d{6}$/', $result->offerNumber);
        $this->assertSame([200_000, 1], [$result->total, $result->lineCount]);
        $this->assertSame(0, Offer::count());
        $this->assertSame(0, Company::count());
        $this->assertSame(0, User::whereNotNull('phone')->count());
        Queue::assertNothingPushed();
        $this->assertTrue(app(QuoteList::class)->isEmpty());
    }

    public function test_an_empty_list_is_refused(): void
    {
        $errors = $this->errorsOf(fn () => app(QuoteRequest::class)->submit($this->input(), '10.0.0.1', 'uz'));

        $this->assertSame(__('website.request.errors.empty'), $errors['quote_list']);
    }

    public function test_at_most_5_requests_per_10_minutes_per_ip(): void
    {
        foreach (range(1, 5) as $i) {
            $this->submit(['phone' => '+99890000000'.$i]);
        }

        $errors = $this->errorsOf(fn () => $this->submit(['phone' => '+998900000009']));
        $this->assertArrayHasKey('throttle', $errors);
        $this->assertSame(5, Offer::count());

        $this->submit(['phone' => '+998900000009'], '10.0.0.2');
        $this->assertSame(6, Offer::count());

        $this->travel(11)->minutes();
        $this->submit(['phone' => '+998900000008']);
        $this->assertSame(7, Offer::count());
    }

    public function test_at_most_3_requests_per_hour_per_phone(): void
    {
        foreach (range(1, 3) as $i) {
            $this->submit([], "10.0.1.{$i}");
        }

        $this->assertArrayHasKey('throttle', $this->errorsOf(fn () => $this->submit([], '10.0.1.9')));
        $this->assertSame(3, Offer::count());

        RateLimiter::clear('quote-request:phone:998901234567');
        $this->submit([], '10.0.1.9');
        $this->assertSame(4, Offer::count());
    }

    public function test_invalid_input_does_not_count_against_the_limits(): void
    {
        foreach (range(1, 6) as $i) {
            $this->errorsOf(fn () => $this->submit(['consent' => false]));
        }

        $this->submit();
        $this->assertSame(1, Offer::count());
    }

    public function test_a_blocked_matched_client_still_gets_the_draft(): void
    {
        $company = Company::factory()->create(['tax_id' => '301234567', 'status' => CompanyStatus::Blocked]);

        $this->submit(['stir' => '301234567']);

        $this->assertSame($company->id, Offer::sole()->company_id);
    }
}
