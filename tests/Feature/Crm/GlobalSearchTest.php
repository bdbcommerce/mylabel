<?php

namespace Tests\Feature\Crm;

use App\Enums\LeadSource;
use App\Enums\RegistrationStatus;
use App\Enums\TelegramSource;
use App\Livewire\Crm\GlobalSearch;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\Product;
use App\Models\SalesContract;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Search\CrmSearch;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CRM top-bar search (S9, spec .claude/crm/top-bar-search.html #spec): groups per permission, the same visibility
 * scope as each list, exact match first, inactive last, 5 rows + "See all" (?q=) per group, throttle, no box for
 * delivery.
 */
class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function search(User $user, string $term): array
    {
        return app(CrmSearch::class)->search($user, $term);
    }

    /**
     * @return array<string, list<string>>
     */
    private function titles(User $user, string $term): array
    {
        return collect($this->search($user, $term))->mapWithKeys(fn (array $group): array => [$group['key'] => array_column($group['rows'], 'title')])->all();
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: ?string}>
     */
    public static function roleGroups(): array
    {
        return [
            'admin' => ['admin', ['offers', 'orders', 'companies', 'products', 'price-agreements', 'leads', 'tenders'], 'Customers & suppliers'],
            'sales-manager' => ['sales-manager', ['offers', 'orders', 'companies', 'products', 'price-agreements', 'leads', 'tenders'], 'Customers'],
            'operator' => ['operator', ['offers', 'orders', 'companies', 'products'], 'Customers'],
            'finance' => ['finance', ['orders', 'companies', 'price-agreements'], 'Customers & suppliers'],
            'technical-service' => ['technical-service', ['companies', 'products'], 'Customers & suppliers'],
            'purchase-manager' => ['purchase-manager', ['companies', 'products'], 'Suppliers'],
            'delivery' => ['delivery', [], null],
        ];
    }

    /**
     * @param  list<string>  $groups
     */
    #[DataProvider('roleGroups')]
    public function test_each_role_searches_only_the_groups_it_may_view(string $role, array $groups, ?string $companiesLabel): void
    {
        app()->setLocale('en');
        $user = $this->staff($role);
        $search = app(CrmSearch::class);

        $this->assertSame($groups, $search->groupsFor($user));

        if ($companiesLabel !== null) {
            $this->assertSame($companiesLabel, $search->groupLabel('companies', $user));
        }

        $response = $this->actingAs($user)->get($user->crmHomeUrl())->assertOk();

        if ($groups === []) {
            $response->assertDontSee('data-crm-search', false)->assertDontSee('aria-keyshortcuts', false);
        } else {
            $response->assertSee('data-crm-search', false)
                ->assertSee('aria-keyshortcuts="Control+K Meta+K /"', false)
                ->assertSee('role="combobox"', false)
                ->assertSee(__('crm.search.hint'));
        }
    }

    public function test_delivery_gets_no_results_even_when_calling_the_component(): void
    {
        $delivery = $this->staff('delivery');
        Product::factory()->create(['name' => 'Qwertix printer']);

        Livewire::actingAs($delivery)->test(GlobalSearch::class)
            ->set('term', 'Qwertix')
            ->assertViewHas('results', [])
            ->assertDontSee('Qwertix printer');
    }

    public function test_a_sales_manager_never_sees_another_managers_offers_orders_or_leads(): void
    {
        $managerTwo = $this->staff('sales-manager');
        $managerThree = $this->staff('sales-manager');
        $own = Company::factory()->managedBy($managerTwo)->create(['legal_name' => 'Qwertix Own MChJ']);
        $foreign = Company::factory()->managedBy($managerThree)->create(['legal_name' => 'Qwertix Foreign MChJ']);

        $ownOffer = Offer::factory()->for($own)->create();
        $foreignOffer = Offer::factory()->for($foreign)->create(['created_by' => $managerThree->id]);
        $authoredOffer = Offer::factory()->for($foreign)->create(['created_by' => $managerTwo->id]);
        $ownOrder = Order::factory()->for($own)->create();
        $foreignOrder = Order::factory()->for($foreign)->create(['created_by' => $managerThree->id]);
        // An unassigned website draft: only the roles that see every offer (admin, operator).
        $websiteDraft = Offer::factory()->for(Company::factory()->create(['legal_name' => 'Qwertix Web MChJ', 'manager_id' => null]))->create(['manager_id' => null, 'created_by' => null]);

        Lead::factory()->create(['name' => 'Qwertix own lead', 'manager_id' => $managerTwo->id]);
        Lead::factory()->create(['name' => 'Qwertix unassigned lead', 'manager_id' => null]);
        Lead::factory()->create(['name' => 'Qwertix foreign lead', 'manager_id' => $managerThree->id]);

        $results = $this->titles($managerTwo, 'qwertix');

        $this->assertEqualsCanonicalizing([$ownOffer->number, $authoredOffer->number], $results['offers']);
        $this->assertSame([$ownOrder->number], $results['orders']);
        $this->assertEqualsCanonicalizing(['Qwertix own lead', 'Qwertix unassigned lead'], $results['leads']);
        $this->assertNotContains($foreignOffer->number, $results['offers']);
        $this->assertNotContains($websiteDraft->number, $results['offers']);
        $this->assertNotContains($foreignOrder->number, $results['orders']);

        // The other manager sees their own side only.
        $other = $this->titles($managerThree, 'qwertix');
        $this->assertEqualsCanonicalizing([$foreignOffer->number, $authoredOffer->number], $other['offers']);
        $this->assertSame([$foreignOrder->number], $other['orders']);
        $this->assertEqualsCanonicalizing(['Qwertix foreign lead', 'Qwertix unassigned lead'], $other['leads']);

        // Admin and operator see every offer, incl. the unassigned website draft; admin sees every lead.
        $admin = $this->titles($this->staff('admin'), 'qwertix');
        $this->assertCount(4, $admin['offers']);
        $this->assertContains($websiteDraft->number, $admin['offers']);
        $this->assertCount(3, $admin['leads']);
        $this->assertContains($websiteDraft->number, $this->titles($this->staff('operator'), 'qwertix')['offers']);

        // Finance sees every order but no offers or leads.
        $finance = $this->titles($this->staff('finance'), 'qwertix');
        $this->assertEqualsCanonicalizing([$ownOrder->number, $foreignOrder->number], $finance['orders']);
        $this->assertArrayNotHasKey('offers', $finance);
        $this->assertArrayNotHasKey('leads', $finance);
    }

    public function test_the_rendered_box_of_a_sales_manager_does_not_leak_other_managers_records(): void
    {
        $managerTwo = $this->staff('sales-manager');
        $managerThree = $this->staff('sales-manager');
        $foreignOffer = Offer::factory()->for(Company::factory()->managedBy($managerThree)->create(['legal_name' => 'Qwertix Foreign MChJ']))->create(['created_by' => $managerThree->id]);

        Livewire::actingAs($managerTwo)->test(GlobalSearch::class)
            ->set('term', 'Qwertix')
            ->assertSeeHtml('<mark class="rounded-sm bg-yellow-200 text-ink">Qwertix</mark> Foreign MChJ') // the client itself: every sales manager sees every client
            ->assertDontSee($foreignOffer->number);
    }

    public function test_company_sides_follow_customers_view_and_suppliers_view(): void
    {
        Company::factory()->client()->create(['legal_name' => 'Qwertix Client MChJ']);
        Company::factory()->supplier()->create(['legal_name' => 'Qwertix Supplier MChJ']);
        Company::factory()->clientAndSupplier()->create(['legal_name' => 'Qwertix Both MChJ']);

        $this->assertEqualsCanonicalizing(['Qwertix Client MChJ', 'Qwertix Both MChJ'], $this->titles($this->staff('sales-manager'), 'qwertix')['companies']);
        $this->assertEqualsCanonicalizing(['Qwertix Supplier MChJ', 'Qwertix Both MChJ'], $this->titles($this->staff('purchase-manager'), 'qwertix')['companies']);
        $this->assertCount(3, $this->titles($this->staff('admin'), 'qwertix')['companies']);
        $this->assertCount(3, $this->titles($this->staff('finance'), 'qwertix')['companies']);
    }

    public function test_an_exact_number_ranks_first_is_flagged_and_moves_its_group_to_the_top(): void
    {
        $admin = $this->staff('admin');
        Product::factory()->create(['name' => 'Label roll', 'sku' => 'QX-421']);
        Product::factory()->create(['name' => 'Ribbon', 'sku' => 'QX-4210']);
        // An offer that matches through its client name only: offers come first in the fixed order.
        Offer::factory()->for(Company::factory()->create(['legal_name' => 'QX-421 Savdo MChJ']))->create();

        $groups = $this->search($admin, 'qx-421');

        $this->assertSame('products', $groups[0]['key']);
        $this->assertTrue($groups[0]['exact']);
        $this->assertSame('QX-421', mb_substr($groups[0]['rows'][0]['meta'][0], 4));
        $this->assertTrue($groups[0]['rows'][0]['exact']);
        $this->assertFalse($groups[0]['rows'][1]['exact']);
        $this->assertSame(['products', 'offers', 'companies'], array_column($groups, 'key'));

        // Only the full number is exact; a fragment matches like the list does.
        $fragment = $this->search($admin, 'qx-42');
        $this->assertSame(['offers', 'companies', 'products'], array_column($fragment, 'key'));
        $this->assertFalse(collect($fragment)->contains('exact', true));

        // The rendered option carries data-exact (Alpine highlights it on arrival).
        Livewire::actingAs($admin)->test(GlobalSearch::class)
            ->set('term', 'QX-421')
            ->assertSeeHtml('data-exact')
            ->assertSee(__('crm.search.exact'));
    }

    public function test_an_exact_order_contract_or_1c_number_is_shown_as_matched_by(): void
    {
        app()->setLocale('en');
        $admin = $this->staff('admin');
        $company = Company::factory()->create();
        $contract = SalesContract::factory()->forCompany($company)->create(['number' => 'QXC-2026/0039']);
        $order = Order::factory()->for($company)->create(['sales_contract_id' => $contract->id, 'external_1c_number' => 'ЗК-QX0379']);

        $byContract = $this->search($admin, 'QXC-2026/0039')[0];
        $this->assertSame('orders', $byContract['key']);
        $this->assertSame($order->number, $byContract['rows'][0]['title']);
        $this->assertTrue($byContract['rows'][0]['exact']);
        $this->assertSame(['label' => 'Contract', 'value' => 'QXC-2026/0039'], $byContract['rows'][0]['matched']);

        // 1C numbers may be Cyrillic; any case matches (SearchTerm variants).
        $byOneC = $this->search($admin, 'зк-qx0379')[0];
        $this->assertTrue($byOneC['rows'][0]['exact']);
        $this->assertSame('1C', $byOneC['rows'][0]['matched']['label']);
    }

    public function test_inactive_records_rank_after_active_ones_and_converted_leads_rank_as_normal(): void
    {
        $admin = $this->staff('admin');
        $this->travel(-2)->days();
        Product::factory()->create(['name' => 'Qwertix active older']);
        Lead::factory()->create(['name' => 'Qwertix lead new older', 'manager_id' => null]);
        $this->travelBack();
        Product::factory()->archived()->create(['name' => 'Qwertix archived newer']);
        Product::factory()->draft()->create(['name' => 'Qwertix draft newest']);
        Lead::factory()->lost()->create(['name' => 'Qwertix lead lost newer']);
        Lead::factory()->converted()->create(['name' => 'Qwertix lead converted newer']);

        $results = $this->titles($admin, 'qwertix');

        $this->assertSame(['Qwertix draft newest', 'Qwertix active older', 'Qwertix archived newer'], $results['products']);
        $this->assertSame(['Qwertix lead converted newer', 'Qwertix lead new older', 'Qwertix lead lost newer'], $results['leads']);
    }

    public function test_companies_include_archived_pending_and_blocked_with_a_badge_after_active_ones(): void
    {
        app()->setLocale('en');
        $admin = $this->staff('admin');
        Company::factory()->create(['legal_name' => 'Qwertix Archived'])->delete();
        Company::factory()->blocked()->create(['legal_name' => 'Qwertix Blocked']);
        Company::factory()->create(['legal_name' => 'Qwertix Pending', 'registration_status' => RegistrationStatus::Pending]);
        $this->travel(-1)->days();
        Company::factory()->create(['legal_name' => 'Qwertix Active']);
        $this->travelBack();

        $rows = collect($this->search($admin, 'qwertix'))->firstWhere('key', 'companies')['rows'];

        $this->assertSame('Qwertix Active', $rows[0]['title']);
        $this->assertSame(['label' => 'Active', 'tone' => 'ok'], $rows[0]['badges'][0]);
        $this->assertEqualsCanonicalizing(['Archived', 'Blocked', 'Waiting for approval'], array_map(fn (array $row): string => $row['badges'][0]['label'], array_slice($rows, 1)));
    }

    public function test_a_group_shows_five_rows_and_see_all_only_when_there_is_a_sixth(): void
    {
        $admin = $this->staff('admin');
        Product::factory()->count(5)->sequence(fn ($sequence) => ['name' => 'Qwertix five '.$sequence->index])->create();

        $group = $this->search($admin, 'Qwertix five')[0];
        $this->assertCount(5, $group['rows']);
        $this->assertSame([], $group['links']);

        Product::factory()->create(['name' => 'Qwertix five 6']);
        $group = $this->search($admin, 'Qwertix five')[0];
        $this->assertCount(5, $group['rows']);
        $this->assertSame([route('crm.products', ['q' => 'Qwertix five'])], array_column($group['links'], 'url'));

        // Companies with both sides: links to Customers and Suppliers.
        Company::factory()->count(6)->sequence(fn ($sequence) => ['legal_name' => 'Qwertix Co '.$sequence->index])->create();
        $companies = collect($this->search($admin, 'Qwertix Co'))->firstWhere('key', 'companies');
        $this->assertSame([route('crm.customers', ['q' => 'Qwertix Co']), route('crm.suppliers', ['q' => 'Qwertix Co'])], array_column($companies['links'], 'url'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function listPages(): array
    {
        return [
            'offers' => ['crm.offers', 'offer'],
            'orders' => ['crm.orders', 'order'],
            'customers' => ['crm.customers', 'client'],
            'suppliers' => ['crm.suppliers', 'supplier'],
            'products' => ['crm.products', 'product'],
            'price agreements' => ['crm.price-agreements', 'agreement'],
            'leads' => ['crm.leads', 'lead'],
        ];
    }

    #[DataProvider('listPages')]
    public function test_see_all_opens_the_list_with_the_search_prefilled(string $route, string $kind): void
    {
        $admin = $this->staff('admin');
        [$match, $other] = match ($kind) {
            'offer' => [Offer::factory()->for(Company::factory()->create(['legal_name' => 'Qwertix Match']))->create()->number, Offer::factory()->for(Company::factory()->create(['legal_name' => 'Zzother Firm']))->create()->number],
            'order' => [Order::factory()->for(Company::factory()->create(['legal_name' => 'Qwertix Match']))->create()->number, Order::factory()->for(Company::factory()->create(['legal_name' => 'Zzother Firm']))->create()->number],
            'client' => [Company::factory()->create(['legal_name' => 'Qwertix Match'])->legal_name, Company::factory()->create(['legal_name' => 'Zzother Firm'])->legal_name],
            'supplier' => [Company::factory()->supplier()->create(['legal_name' => 'Qwertix Match'])->legal_name, Company::factory()->supplier()->create(['legal_name' => 'Zzother Firm'])->legal_name],
            'product' => [Product::factory()->create(['name' => 'Qwertix Match'])->name, Product::factory()->create(['name' => 'Zzother Thing'])->name],
            'agreement' => [PriceAgreement::factory()->for(Company::factory()->create(['legal_name' => 'Qwertix Match']))->create()->number, PriceAgreement::factory()->for(Company::factory()->create(['legal_name' => 'Zzother Firm']))->create()->number],
            'lead' => [Lead::factory()->create(['name' => 'Qwertix Match'])->name, Lead::factory()->create(['name' => 'Zzother Person'])->name],
        };

        $this->actingAs($admin)->get(route($route, ['q' => 'Qwertix']))
            ->assertOk()
            ->assertSee($match)
            ->assertDontSee($other);
    }

    public function test_lead_message_text_does_not_match_but_name_and_phone_do(): void
    {
        $admin = $this->staff('admin');
        $lead = Lead::factory()->create(['name' => 'Bobur Toshev', 'manager_id' => null, 'source' => LeadSource::TelegramMainProfile, 'contact_phone' => '998901234567', 'company_name' => null]);
        $person = TelegramAccount::factory()->create(['lead_id' => $lead->id]);
        $conversation = TelegramConversation::factory()->create(['source' => TelegramSource::MainProfile, 'telegram_account_id' => $person->id, 'chat_id' => $person->telegram_user_id, 'chat_key' => 'main:1:'.$person->telegram_user_id]);
        TelegramMessage::factory()->for($conversation, 'conversation')->create(['text' => 'Qwertixprinter kerak', 'source' => TelegramSource::MainProfile]);

        $this->assertArrayNotHasKey('leads', $this->titles($admin, 'Qwertixprinter'));
        // The leads list still searches message text.
        $this->actingAs($admin)->get(route('crm.leads', ['q' => 'Qwertixprinter']))->assertSee('Bobur Toshev');

        $this->assertSame(['Bobur Toshev'], $this->titles($admin, 'bobur')['leads']);
        $this->assertSame(['Bobur Toshev'], $this->titles($admin, '90 123 45')['leads']);
    }

    /**
     * QA (S9): the company row's second line is translated in every language (no raw translation keys).
     */
    public function test_company_row_meta_is_translated_in_every_language(): void
    {
        $admin = $this->staff('admin');
        Company::factory()->clientAndSupplier()->create(['legal_name' => 'Qwertix Both MChJ', 'tax_id' => '301234567']);

        foreach (['uz', 'ru', 'en'] as $locale) {
            app()->setLocale($locale);
            $meta = collect($this->search($admin, 'qwertix'))->firstWhere('key', 'companies')['rows'][0]['meta'];

            foreach ($meta as $part) {
                $this->assertStringNotContainsString('companies.', $part, "Raw translation key in the {$locale} company row");
            }
        }

        app()->setLocale('en');
        $this->assertSame(['STIR 301234567', 'Client / Supplier'], collect($this->search($admin, 'qwertix'))->firstWhere('key', 'companies')['rows'][0]['meta']);
    }

    public function test_phones_match_only_a_phone_like_term_in_the_top_bar_but_lists_are_unchanged(): void
    {
        $admin = $this->staff('admin');
        $company = Company::factory()->create(['legal_name' => 'Phone Only MChJ', 'phone' => '998712200000', 'tax_id' => '301111111']);
        $contact = User::factory()->create(['phone' => '998902201111']);
        CompanyUser::factory()->create(['company_id' => $company->id, 'user_id' => $contact->id]);
        Lead::factory()->create(['name' => 'Phone Only Lead', 'contact_phone' => '998932203344', 'company_name' => null]);
        Product::factory()->create(['name' => 'Zebra ZD220 printer']);

        // A product model with digits finds the product, never phones.
        $this->assertSame(['products' => ['Zebra ZD220 printer']], $this->titles($admin, 'Zebra ZD220'));
        $this->assertSame(['products' => ['Zebra ZD220 printer']], $this->titles($admin, 'ZD220'));
        // Fewer than 5 digits is not a phone either.
        $this->assertSame([], $this->titles($admin, '2200'));

        // A phone-like term (digits, spaces, +, -, parentheses; 5+ digits) matches company, contact and lead phones.
        $this->assertSame(['Phone Only MChJ'], $this->titles($admin, '(71) 220-00')['companies']);
        $this->assertSame(['Phone Only MChJ'], $this->titles($admin, '+998 90 220 11')['companies']);
        $this->assertSame(['Phone Only Lead'], $this->titles($admin, '93 220 33')['leads']);

        // The lists keep matching phones from 3 digits, whatever else the term contains.
        $this->actingAs($admin)->get(route('crm.customers', ['q' => '2200']))->assertSee('Phone Only MChJ');
        $this->actingAs($admin)->get(route('crm.leads', ['q' => '2203']))->assertSee('Phone Only Lead');
    }

    public function test_looks_like_phone(): void
    {
        foreach (['+998 90 123 45 67', '(71) 200-45', '12345', '90-123'] as $phone) {
            $this->assertTrue(CrmSearch::looksLikePhone($phone), $phone);
        }

        foreach (['Zebra ZD220', 'ZD22045', '1234', 'ORD-2026-000045', '305 112 44a'] as $notPhone) {
            $this->assertFalse(CrmSearch::looksLikePhone($notPhone), $notPhone);
        }
    }

    public function test_a_company_found_by_a_contact_phone_says_so(): void
    {
        app()->setLocale('en');
        $admin = $this->staff('admin');
        $company = Company::factory()->create(['legal_name' => 'Phone Match MChJ', 'phone' => '998711112233']);
        $contact = User::factory()->create(['phone' => '998935554107']);
        CompanyUser::factory()->create(['company_id' => $company->id, 'user_id' => $contact->id]);

        $row = collect($this->search($admin, '93 555 41'))->firstWhere('key', 'companies')['rows'][0];

        $this->assertSame('Phone Match MChJ', $row['title']);
        $this->assertSame(['label' => 'Contact phone', 'value' => '+998 93 555 41 07'], $row['matched']);
    }

    public function test_search_terms_follow_search_term_rules_and_matches_are_marked_and_escaped(): void
    {
        $admin = $this->staff('admin');
        Company::factory()->create(['legal_name' => 'Gʻijduvon <b>Savdo</b>']);
        Product::factory()->create(['name' => 'Ёлка 100%']);

        $this->assertSame(['Gʻijduvon <b>Savdo</b>'], $this->titles($admin, "g'ijduvon")['companies']);
        $this->assertSame(['Ёлка 100%'], $this->titles($admin, 'елка')['products']);
        $this->assertArrayNotHasKey('products', $this->titles($admin, 'лка 1000'));

        $this->assertSame('<mark class="rounded-sm bg-yellow-200 text-ink">Gʻijduvon</mark> &lt;b&gt;Savdo&lt;/b&gt;', (string) CrmSearch::mark('Gʻijduvon <b>Savdo</b>', "g'ijduvon"));

        Livewire::actingAs($admin)->test(GlobalSearch::class)
            ->set('term', "g'ijduvon")
            ->assertSeeHtml('&lt;b&gt;Savdo&lt;/b&gt;')
            ->assertDontSeeHtml('<b>Savdo</b>');
    }

    public function test_a_term_under_three_characters_sends_no_search_and_counts_nothing(): void
    {
        $admin = $this->staff('admin');
        Product::factory()->create(['name' => 'Qw printer']);

        Livewire::actingAs($admin)->test(GlobalSearch::class)
            ->set('term', ' qw ')
            ->assertViewHas('results', [])
            ->assertViewHas('searched', '');

        $this->assertSame(0, RateLimiter::attempts('crm-search:'.$admin->id));
        $this->assertSame([], $this->search($admin, 'qw'));
    }

    public function test_the_search_is_throttled_at_sixty_a_minute_per_user(): void
    {
        $admin = $this->staff('admin');
        $colleague = $this->staff('admin');
        Product::factory()->create(['name' => 'Qwertix printer']);

        foreach (range(1, CrmSearch::THROTTLE_PER_MINUTE) as $attempt) {
            RateLimiter::hit('crm-search:'.$admin->id, 60);
        }

        Livewire::actingAs($admin)->test(GlobalSearch::class)
            ->set('term', 'Qwertix')
            ->assertViewHas('throttled', true)
            ->assertViewHas('results', [])
            ->assertSee(__('crm.search.throttled'))
            ->assertDontSee('printer');

        // Another user is not affected.
        Livewire::actingAs($colleague)->test(GlobalSearch::class)
            ->set('term', 'Qwertix')
            ->assertViewHas('throttled', false)
            ->assertSee('printer');
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_results(): void
    {
        $admin = $this->staff('admin');
        $company = Company::factory()->create(['legal_name' => 'Qwertix One']);
        Offer::factory()->for($company)->create();
        Order::factory()->for($company)->create();
        Product::factory()->create(['name' => 'Qwertix One']);
        PriceAgreement::factory()->for($company)->create();
        Lead::factory()->create(['name' => 'Qwertix One', 'manager_id' => $admin->id]);

        $queries = function (string $term) use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->search($admin, $term);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $queries('Qwertix'); // loads the user's permissions once
        $few = $queries('Qwertix');

        $many = Company::factory()->count(6)->sequence(fn ($sequence) => ['legal_name' => 'Qwertix Many '.$sequence->index])->create();
        $many->each(function (Company $company) use ($admin): void {
            Offer::factory()->for($company)->create();
            Order::factory()->for($company)->create();
            PriceAgreement::factory()->for($company)->create();
            Product::factory()->create(['name' => $company->legal_name]);
            Lead::factory()->create(['name' => $company->legal_name, 'manager_id' => $admin->id]);
        });

        $this->assertSame($few, $queries('Qwertix'));
        // Six groups: one query each plus their fixed eager loads.
        $this->assertLessThanOrEqual(14, $few);
    }

    public function test_the_live_region_text_counts_results_and_groups(): void
    {
        app()->setLocale('en');
        $admin = $this->staff('admin');
        Product::factory()->count(2)->sequence(['name' => 'Qwertix A'], ['name' => 'Qwertix B'])->create();
        Lead::factory()->create(['name' => 'Qwertix C']);

        Livewire::actingAs($admin)->test(GlobalSearch::class)
            ->set('term', 'Qwertix')
            ->assertViewHas('announcement', '3 results in 2 groups');

        Livewire::actingAs($admin)->test(GlobalSearch::class)
            ->set('term', 'Nothingmatches')
            ->assertSee('Nothing found for “Nothingmatches”.');
    }

    public function test_russian_result_counts_use_russian_plural_forms(): void
    {
        app()->setLocale('ru');

        $this->assertSame('21 результат в 1 группе', trans_choice('crm.search.results', 21, ['count' => 21, 'groups' => trans_choice('crm.search.groups', 1, ['count' => 1])]));
        $this->assertSame('22 результата в 2 группах', trans_choice('crm.search.results', 22, ['count' => 22, 'groups' => trans_choice('crm.search.groups', 2, ['count' => 2])]));
        $this->assertSame('11 результатов в 5 группах', trans_choice('crm.search.results', 11, ['count' => 11, 'groups' => trans_choice('crm.search.groups', 5, ['count' => 5])]));
        $this->assertSame('Введите ещё 2 символа', trans_choice('crm.search.more_chars', 2, ['count' => 2]));
    }
}
