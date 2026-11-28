<?php

namespace Tests\Feature\Crm;

use App\Enums\IntegrationLogStatus;
use App\Enums\OfferSource;
use App\Enums\OneCSyncType;
use App\Enums\RegistrationSource;
use App\Enums\RegistrationStatus;
use App\Enums\SyncState;
use App\Enums\SyncTrigger;
use App\Livewire\Crm\Offers\Index as OffersIndex;
use App\Livewire\Crm\Registrations\Index as RegistrationsIndex;
use App\Models\CompanyRegistration;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\OneC\OfferSync;
use App\Services\OneC\SyncRunner;
use App\Services\Registrations\RegistrationReview;
use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteRequest;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA additions for S4 (2026-11-03): the approve → 1C chain run for real against a fake 1C (sync queue), no 24 h
 * flag for a pending company's draft, finance refused everywhere, and a Mini App join that approves a pending
 * website company running the draft hooks.
 */
class WebsiteRequestsQaTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        config(['queue.default' => 'sync', 'one_c.base_url' => null, 'one_c.token' => null, 'one_c.offers_debounce_seconds' => 0]);
        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->product = Product::factory()->create(['base_price' => 100_000]);
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function request(array $input = []): Offer
    {
        app(QuoteList::class)->add($this->product->id, 2);
        $number = app(QuoteRequest::class)->submit(array_merge([
            'name' => 'Aziz Karimov', 'phone' => '+998901234567', 'company_name' => 'Yangi Savdo MChJ',
            'delivery' => 'agree', 'contact_preference' => 'phone', 'consent' => true,
        ], $input), '10.0.0.1', 'uz')->offerNumber;

        return Offer::where('number', $number)->sole();
    }

    private function configureOneC(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret',
            'one_c.endpoints.offers.method' => 'POST', 'one_c.endpoints.offers.path' => '/offers',
            'one_c.endpoints.offers.response_id_path' => 'id',
            'one_c.endpoints.company_create.method' => 'POST', 'one_c.endpoints.company_create.path' => '/companies',
            'one_c.endpoints.company_create.response_id_path' => 'id',
        ]);
    }

    public function test_approve_creates_the_company_in_1c_first_then_pushes_the_draft_with_its_1c_id(): void
    {
        $this->configureOneC();
        Http::fake([
            '1c.test/hs/crm/companies*' => Http::response(['id' => 'C-777']),
            '1c.test/hs/crm/offers*' => Http::response(['id' => 'O-555', 'number' => '1C-0001']),
        ]);

        $offer = $this->request(['stir' => '309555555']);
        Http::assertNothingSent();

        app(RegistrationReview::class)->approve(CompanyRegistration::sole(), $this->staff('admin'), stirChecked: true);

        $paths = collect(Http::recorded())->map(fn (array $pair): string => parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
        $this->assertSame(['/hs/crm/companies', '/hs/crm/offers'], $paths);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/companies') && $request['tax_id'] === '309555555');
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/offers') && $request['company_external_id'] === 'C-777');

        $offer->refresh();
        $this->assertSame(SyncState::Synced, $offer->sync_state);
        $this->assertSame('O-555', $offer->external_1c_id);
        $this->assertSame('C-777', $offer->company->external_1c_id);
    }

    public function test_a_pending_company_draft_edited_over_24_hours_is_never_sent_or_flagged(): void
    {
        $this->configureOneC();
        Http::fake(['*' => Http::response([], 500)]);
        $admin = $this->staff('admin');
        $offer = $this->request();

        $this->travel(25)->hours();
        app(OfferWorkflow::class)->update($offer->refresh(), $admin, ['company_id' => $offer->company_id, 'contact_user_id' => $offer->contact_user_id, 'valid_until' => now()->addDays(20)->toDateString()], [[
            'product_id' => $this->product->id, 'qty' => 3, 'unit_price' => null, 'discount_pct' => 0,
        ]]);
        app(OfferSync::class)->push($offer->id);
        OfferSync::retryAllNow();
        app(OfferSync::class)->push($offer->id);

        Http::assertNothingSent();
        $this->assertSame(SyncState::Pending, $offer->refresh()->sync_state);
        $this->assertFalse(OfferSync::dueQuery()->whereKey($offer->id)->exists());
        $this->assertSame(0, IntegrationLog::where('status', IntegrationLogStatus::Failed)->count());
    }

    public function test_finance_cannot_open_registrations_or_website_offers_or_call_review_actions(): void
    {
        $finance = $this->staff('finance');
        $this->request();
        $registration = CompanyRegistration::sole();

        $this->actingAs($finance)->get(route('crm.registrations'))->assertForbidden();
        $this->actingAs($finance)->get(route('crm.offers'))->assertForbidden();
        Livewire::actingAs($finance)->test(RegistrationsIndex::class)->assertForbidden();
        Livewire::actingAs($finance)->test(OffersIndex::class)->assertForbidden();

        $this->expectException(AuthorizationException::class);
        app(RegistrationReview::class)->approve($registration, $finance, stirChecked: true);
    }

    public function test_operator_cannot_approve_reject_or_recheck_by_direct_calls(): void
    {
        $operator = $this->staff('operator');
        $this->request(['stir' => '309555555']);
        $registration = CompanyRegistration::sole();

        Livewire::actingAs($operator)->test(RegistrationsIndex::class)->call('approve', $registration->id, null, null, [], true)->assertForbidden();
        Livewire::actingAs($operator)->test(RegistrationsIndex::class)->call('reject', $registration->id, 'not_business', 'x')->assertForbidden();
        Livewire::actingAs($operator)->test(RegistrationsIndex::class)->call('recheckStir', $registration->id)->assertForbidden();

        $this->assertTrue($registration->refresh()->isPending());
        $this->assertSame(25, $operator->getAllPermissions()->count());
    }

    public function test_a_mini_app_join_that_approves_a_pending_website_company_runs_the_draft_hooks(): void
    {
        $offer = $this->request(['stir' => '309555555']);
        $website = CompanyRegistration::sole();
        $joiner = User::factory()->create();
        $join = CompanyRegistration::create([
            'user_id' => $joiner->id, 'company_id' => $website->company_id, 'source' => RegistrationSource::MiniApp,
            'full_name' => 'Joiner', 'tax_id' => '309555555', 'company_name' => 'Yangi Savdo MChJ', 'company_types' => ['buyer'],
            'joined_existing_company' => true, 'status' => RegistrationStatus::Pending,
        ]);
        $manager = $this->staff('sales-manager');

        app(RegistrationReview::class)->approve($join, $manager, stirChecked: true);

        $this->assertSame(RegistrationStatus::Approved, $offer->company->refresh()->registration_status);
        $this->assertSame($manager->id, $offer->refresh()->manager_id);
        $this->assertTrue(OfferSync::dueQuery()->whereKey($offer->id)->exists());
    }

    public function test_a_failed_1c_company_create_holds_the_drafts_unflagged_until_a_later_run_creates_it(): void
    {
        $this->configureOneC();
        $companyCreateWorks = false;
        Http::fake(function (Request $request) use (&$companyCreateWorks) {
            if (str_ends_with($request->url(), '/companies')) {
                return $companyCreateWorks ? Http::response(['id' => 'C-777']) : Http::response([], 500);
            }

            return Http::response(['id' => 'O-555', 'number' => '1C-0001']);
        });
        $admin = $this->staff('admin');
        $offer = $this->request(['stir' => '309555555']);

        app(RegistrationReview::class)->approve(CompanyRegistration::sole(), $admin, stirChecked: true);

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/offers'));
        $offer->refresh();
        $this->assertNull($offer->company->external_1c_id);
        $this->assertTrue($offer->awaitsCompanyInOneC());
        $this->assertSame(SyncState::Pending, $offer->sync_state);

        // The wait itself (company create still failing) never sends the offer and never raises the 24 h flag.
        $this->travel(25)->hours();
        OfferSync::retryAllNow();
        app(SyncRunner::class)->run(OneCSyncType::Offers, SyncTrigger::Schedule);
        app(OfferSync::class)->push($offer->id);

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/offers'));
        $this->assertSame(SyncState::Pending, $offer->refresh()->sync_state);
        $this->assertGreaterThan(0, IntegrationLog::where('operation', OneCSyncType::CompanyCreate->operation())->where('status', IntegrationLogStatus::Failed)->count());

        $this->actingAs($admin)->get(route('crm.offers'))
            ->assertSee('data-sync-state="awaiting_company"', false)
            ->assertSee(__('website.crm.sync_awaiting_company'));

        // 1C works again: the scheduled Offers → 1C run creates the company first, then pushes with its 1C id.
        $companyCreateWorks = true;
        OfferSync::retryAllNow();
        app(SyncRunner::class)->run(OneCSyncType::Offers, SyncTrigger::Schedule);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/offers') && $request['company_external_id'] === 'C-777');
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/offers') && $request['company_external_id'] === null);
        $offer->refresh();
        $this->assertSame('C-777', $offer->company->external_1c_id);
        $this->assertSame(SyncState::Synced, $offer->sync_state);
        $this->assertSame('O-555', $offer->external_1c_id);
    }

    public function test_a_company_create_from_sync_now_pushes_the_waiting_drafts(): void
    {
        $this->configureOneC();
        $companyCreateWorks = false;
        Http::fake(function (Request $request) use (&$companyCreateWorks) {
            if (str_ends_with($request->url(), '/companies')) {
                return $companyCreateWorks ? Http::response(['id' => 'C-888']) : Http::response([], 500);
            }

            return Http::response(['id' => 'O-556']);
        });
        $admin = $this->staff('admin');
        $offer = $this->request(['stir' => '309555555']);
        app(RegistrationReview::class)->approve(CompanyRegistration::sole(), $admin, stirChecked: true);

        $companyCreateWorks = true;
        app(SyncRunner::class)->run(OneCSyncType::CompanyCreate, SyncTrigger::Manual, $admin);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/offers') && $request['company_external_id'] === 'C-888');
        $this->assertSame('O-556', $offer->refresh()->external_1c_id);
    }

    public function test_a_sales_manager_sees_every_website_draft_in_the_registration_but_links_only_the_visible_ones(): void
    {
        $manager = $this->staff('sales-manager');
        $unassigned = $this->request(['stir' => '309555555']);
        $registration = CompanyRegistration::sole();
        $own = Offer::factory()->create([
            'company_id' => $registration->company_id, 'source' => OfferSource::Website, 'manager_id' => $manager->id, 'total' => 1_234_000,
        ]);
        $this->assertNull($unassigned->manager_id);
        $this->assertFalse($manager->can('view', $unassigned));

        $html = Livewire::actingAs($manager)->test(RegistrationsIndex::class, ['selected' => (string) $registration->id])->html();
        $amount = fn (Offer $offer): string => number_format((float) $offer->total, 0, ',', "\u{00A0}");

        $this->assertStringNotContainsString(__('website.crm.registration.no_drafts'), $html);
        $this->assertStringContainsString($unassigned->number, $html);
        $this->assertStringContainsString($amount($unassigned), $html);
        $this->assertStringNotContainsString(route('crm.offers.show', $unassigned), $html);
        $this->assertMatchesRegularExpression('/<div[^>]*data-website-draft="'.$unassigned->id.'"[^>]*data-website-draft-unlinked/', $html);

        $this->assertStringContainsString($own->number, $html);
        $this->assertStringContainsString($amount($own), $html);
        $this->assertStringContainsString('href="'.route('crm.offers.show', $own).'"', $html);

        // Admin keeps a link for every draft.
        $adminHtml = Livewire::actingAs($this->staff('admin'))->test(RegistrationsIndex::class, ['selected' => (string) $registration->id])->html();
        $this->assertStringContainsString('href="'.route('crm.offers.show', $unassigned).'"', $adminHtml);
        $this->assertStringNotContainsString('data-website-draft-unlinked', $adminHtml);
    }

    public function test_the_offers_nav_badge_has_a_screen_reader_label_in_every_language(): void
    {
        $this->request();

        foreach (['uz', 'ru', 'en'] as $locale) {
            $this->assertNotSame('crm.nav.badge.offers', trans_choice('crm.nav.badge.offers', 1, ['count' => 1], $locale), $locale);
            $admin = $this->staff('admin');
            $admin->forceFill(['locale' => $locale])->save();

            $html = $this->actingAs($admin)->get(route('crm.dashboard'))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/data-nav-badge="offers">\s*1/', $html);
            $this->assertStringNotContainsString('crm.nav.badge', $html, $locale);
            $this->assertStringContainsString(e(trans_choice('crm.nav.badge.offers', 1, ['count' => 1], $locale)), $html, $locale);
        }
    }

    public function test_the_registrations_intro_covers_website_requests_too(): void
    {
        foreach (['uz' => 'sayt', 'ru' => 'сайт', 'en' => 'website'] as $locale => $word) {
            $this->assertStringContainsString($word, __('crm.registrations.intro', [], $locale), $locale);
            $this->assertStringContainsString('Telegram Mini App', __('crm.registrations.intro', [], $locale), $locale);
        }

        $this->actingAs($this->staff('admin'))->get(route('crm.registrations'))->assertOk()->assertSee(__('crm.registrations.intro', [], 'uz'));
    }
}
