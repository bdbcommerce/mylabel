<?php

namespace Tests\Feature\Telegram;

use App\Enums\CompanyType;
use App\Enums\ContactStatus;
use App\Enums\OfferStatus;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\User;
use App\Services\Telegram\InitData;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MiniAppApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'assistant-test-token';

    private const TELEGRAM_ID = 610000900;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'services.telegram.bot_token' => self::TOKEN,
            'services.telegram.init_data_ttl' => 3600,
        ]);
    }

    private function initData(?int $authDate = null, string $token = self::TOKEN, string $language = 'uz'): string
    {
        return InitData::sign([
            'auth_date' => (string) ($authDate ?? now()->getTimestamp()),
            'query_id' => 'AAHdF6IQAAAAAN0XohDhrOrc',
            'user' => json_encode(['id' => self::TELEGRAM_ID, 'first_name' => 'Javlon', 'username' => 'javlon_s', 'language_code' => $language]),
        ], $token);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function api(string $method, string $route, array $data = [], ?string $initData = null): TestResponse
    {
        return $this->json($method, route($route), $data, ['Authorization' => 'tma '.($initData ?? $this->initData())]);
    }

    private function linkedPerson(): User
    {
        $user = User::factory()->create(['email' => null]);
        $user->forceFill(['phone' => '998901234567', 'telegram_chat_id' => self::TELEGRAM_ID])->save();

        return $user;
    }

    /**
     * @param  list<CompanyType>  $types
     */
    private function approvedContactOf(array $types): Company
    {
        $company = Company::factory()->create(collect(CompanyType::cases())
            ->mapWithKeys(fn (CompanyType $type): array => [$type->column() => in_array($type, $types, true)])
            ->all());
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $this->linkedPerson()->id, 'status' => ContactStatus::Active]);

        return $company;
    }

    public function test_requests_without_init_data_are_refused(): void
    {
        $this->getJson(route('mini-app.state'))->assertUnauthorized();
    }

    public function test_init_data_signed_with_another_token_is_refused(): void
    {
        $this->api('GET', 'mini-app.state', initData: $this->initData(token: 'someone-elses-token'))->assertUnauthorized();
    }

    public function test_tampered_init_data_is_refused(): void
    {
        $tampered = str_replace('610000900', '610000901', $this->initData());

        $this->api('GET', 'mini-app.state', initData: $tampered)->assertUnauthorized();
    }

    public function test_expired_init_data_is_refused(): void
    {
        $this->api('GET', 'mini-app.state', initData: $this->initData(now()->subHours(2)->getTimestamp()))->assertUnauthorized();
    }

    public function test_valid_init_data_before_sharing_the_contact_asks_for_the_phone(): void
    {
        $this->api('GET', 'mini-app.state')
            ->assertOk()
            ->assertJsonPath('state', 'phone_required')
            ->assertJsonPath('telegram_user.id', self::TELEGRAM_ID)
            ->assertJsonPath('sections', []);
    }

    public function test_a_buyer_gets_offers_and_orders_but_not_purchase_orders(): void
    {
        $company = $this->approvedContactOf([CompanyType::Buyer]);
        $sent = Offer::factory()->for($company)->create(['status' => OfferStatus::Sent]);
        Offer::factory()->for($company)->create(['status' => OfferStatus::Draft]);
        Offer::factory()->create(['status' => OfferStatus::Sent]);

        $this->api('GET', 'mini-app.state')->assertOk()->assertJsonPath('state', 'approved');
        $this->assertEqualsCanonicalizing(
            ['catalog', 'quote_requests', 'offers', 'orders', 'profile', 'manager_contact'],
            $this->api('GET', 'mini-app.sections')->json('sections.*.key'),
        );

        $this->api('GET', 'mini-app.offers')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $sent->id);
        $this->api('GET', 'mini-app.orders')->assertOk();
        $this->api('GET', 'mini-app.purchase-orders')->assertForbidden();
    }

    public function test_a_supplier_gets_purchase_orders_but_not_offers(): void
    {
        $this->approvedContactOf([CompanyType::Supplier]);

        $this->api('GET', 'mini-app.purchase-orders')->assertOk();
        $this->api('GET', 'mini-app.offers')->assertForbidden();
        $this->api('GET', 'mini-app.orders')->assertForbidden();
    }

    public function test_transport_deliveries_are_listed_as_coming_soon(): void
    {
        $this->approvedContactOf([CompanyType::Transport]);

        $sections = collect($this->api('GET', 'mini-app.sections')->json('sections'))->keyBy('key');

        $this->assertFalse($sections['deliveries']['available']);
        $this->assertTrue($sections['manager_contact']['available']);
        $this->assertFalse($sections->has('offers'));
    }

    public function test_a_pending_person_has_no_sections(): void
    {
        $company = Company::factory()->pendingRegistration()->create();
        $user = $this->linkedPerson();
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'status' => ContactStatus::Pending]);
        CompanyRegistration::factory()->create(['user_id' => $user->id, 'company_id' => $company->id]);

        $this->api('GET', 'mini-app.state')->assertOk()->assertJsonPath('state', 'pending')->assertJsonPath('sections', []);
        $this->api('GET', 'mini-app.offers')->assertForbidden();
    }

    public function test_registration_needs_a_shared_phone_first(): void
    {
        $this->api('POST', 'mini-app.registration', ['full_name' => 'Javlon Saidov', 'stir' => '309845120', 'company_types' => ['buyer']])
            ->assertStatus(409);

        $this->assertDatabaseCount('company_registrations', 0);
    }

    public function test_investor_is_never_a_registration_type(): void
    {
        $this->linkedPerson();

        // S12b G2: the investor flag is set only in the CRM with investments.manage.
        $this->api('POST', 'mini-app.registration', ['full_name' => 'Javlon Saidov', 'stir' => '309845120', 'company_types' => ['investor']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['company_types.0']);

        $this->assertDatabaseCount('company_registrations', 0);
        $this->assertNotContains('investor', array_column($this->api('GET', 'mini-app.state')->json('company_types') ?? [], 'value'));
    }

    public function test_registration_validates_the_stir_and_types(): void
    {
        $this->linkedPerson();

        $this->api('POST', 'mini-app.registration', ['full_name' => 'Javlon Saidov', 'stir' => '30984512', 'company_types' => ['shipper']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stir', 'company_types.0']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function languages(): array
    {
        return ['uz' => ['uz'], 'ru' => ['ru'], 'en' => ['en']];
    }

    #[DataProvider('languages')]
    public function test_validation_messages_follow_the_telegram_language(string $language): void
    {
        $this->linkedPerson();

        $response = $this->api('POST', 'mini-app.registration', ['full_name' => 'Javlon Saidov', 'stir' => '309845120', 'company_types' => ['buyer', 'buyer', 'shipper']], $this->initData(language: $language))
            ->assertUnprocessable();

        $attribute = __('telegram.mini_app.fields.company_types', [], $language);
        $this->assertSame(__('validation.enum', ['attribute' => $attribute], $language), $response->json('errors')['company_types.2'][0]);
        $this->assertSame(__('validation.distinct', ['attribute' => $attribute], $language), $response->json('errors')['company_types.0'][0]);
        $this->assertStringNotContainsString('company types.', $response->json('errors')['company_types.2'][0]);
        if ($language !== 'en') {
            $this->assertNotSame(__('validation.enum', ['attribute' => $attribute], 'en'), $response->json('errors')['company_types.2'][0]);
        }
    }

    #[DataProvider('languages')]
    public function test_the_top_level_message_is_the_first_error_without_an_english_summary(string $language): void
    {
        $this->linkedPerson();

        $response = $this->api('POST', 'mini-app.registration', [], $this->initData(language: $language))->assertUnprocessable();

        $errors = $response->json('errors');
        $this->assertGreaterThan(1, count($errors));
        $this->assertSame(collect($errors)->flatten()->first(), $response->json('message'));
        $this->assertStringNotContainsString('(and ', $response->json('message'));
    }

    public function test_uzbek_messages_start_with_a_capital_letter(): void
    {
        $this->linkedPerson();

        $response = $this->api('POST', 'mini-app.registration', ['stir' => '309845120', 'company_types' => ['buyer', 'buyer']], $this->initData(language: 'uz'))
            ->assertUnprocessable();

        foreach (['full_name', 'company_types.0'] as $field) {
            $message = $response->json('errors')[$field][0];
            $this->assertSame(mb_strtoupper(mb_substr($message, 0, 1)), mb_substr($message, 0, 1), "{$field}: {$message}");
        }
    }

    public function test_a_new_stir_creates_a_pending_company_with_the_chosen_types(): void
    {
        $user = $this->linkedPerson();

        $this->api('POST', 'mini-app.registration', [
            'full_name' => 'Javlon Saidov', 'stir' => '309845120', 'company_types' => ['buyer', 'transport'], 'company_name' => 'Alfa Print MChJ',
        ])->assertCreated()->assertJsonPath('state', 'pending');

        $company = Company::where('tax_id', '309845120')->sole();
        $this->assertSame(RegistrationStatus::Pending, $company->registration_status);
        $this->assertSame('Alfa Print MChJ', $company->legal_name);
        $this->assertTrue($company->is_client);
        $this->assertTrue($company->is_transport);
        $this->assertFalse($company->is_supplier);
        $this->assertFalse($company->isActiveClient());

        $this->assertSame(ContactStatus::Pending, CompanyUser::where('company_id', $company->id)->where('user_id', $user->id)->sole()->status);

        $registration = CompanyRegistration::sole();
        $this->assertSame(RegistrationStatus::Pending, $registration->status);
        $this->assertFalse($registration->joined_existing_company);
        $this->assertSame('Javlon Saidov', $user->refresh()->name);
    }

    public function test_an_existing_stir_joins_that_company_as_a_pending_contact(): void
    {
        $existing = Company::factory()->create(['tax_id' => '301998115']);
        $user = $this->linkedPerson();

        $this->api('POST', 'mini-app.registration', ['full_name' => 'Irina Kim', 'stir' => '301998115', 'company_types' => ['supplier']])
            ->assertCreated();

        $this->assertSame(1, Company::where('tax_id', '301998115')->count());
        $existing->refresh();
        $this->assertSame(RegistrationStatus::Approved, $existing->registration_status);
        $this->assertFalse($existing->is_supplier, 'Joining must not change the existing company\'s types.');

        $this->assertSame(ContactStatus::Pending, CompanyUser::where('company_id', $existing->id)->where('user_id', $user->id)->sole()->status);
        $this->assertTrue(CompanyRegistration::sole()->joined_existing_company);
    }

    public function test_a_second_registration_while_one_is_pending_is_refused(): void
    {
        $this->linkedPerson();
        $payload = ['full_name' => 'Javlon Saidov', 'stir' => '309845120', 'company_types' => ['buyer']];

        $this->api('POST', 'mini-app.registration', $payload)->assertCreated();
        $this->api('POST', 'mini-app.registration', array_merge($payload, ['stir' => '309845121']))->assertUnprocessable();

        $this->assertDatabaseCount('company_registrations', 1);
    }
}
