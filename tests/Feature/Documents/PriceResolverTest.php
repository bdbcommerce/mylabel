<?php

namespace Tests\Feature\Documents;

use App\Enums\PriceSource;
use App\Models\Company;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\Pricing\PriceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Precedence (user, 2026-10-17; no quantity tiers): manual > active agreement > price type > 1C base.
 * Manual is the line editor's job; the resolver covers the automatic rules.
 */
class PriceResolverTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private PriceType $dealer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = Product::factory()->create(['base_price' => 1_500_000]);
        $this->dealer = PriceType::factory()->create(['code' => 'dealer']);
        ProductPrice::factory()->for($this->product)->for($this->dealer)->create(['price' => 1_300_000]);
    }

    private function resolve(Company $company, int|float $qty = 1): array
    {
        $resolved = app(PriceResolver::class)->resolve($company, $this->product, $qty);

        return [$resolved->unitPrice, $resolved->source];
    }

    public function test_active_agreement_beats_the_client_price_type(): void
    {
        $company = Company::factory()->create(['price_type_id' => $this->dealer->id]);
        $agreement = PriceAgreement::factory()->active()->for($company)->create(['valid_from' => today()->subMonth(), 'valid_to' => today()->addMonth()]);
        PriceAgreementItem::factory()->for($agreement)->for($this->product)->create(['price' => 1_190_000]);

        $this->assertSame([1_190_000.0, PriceSource::Agreement], $this->resolve($company));
    }

    public function test_agreements_not_in_force_today_are_ignored(): void
    {
        $company = Company::factory()->create(['price_type_id' => $this->dealer->id]);
        foreach ([
            PriceAgreement::factory()->active()->for($company)->create(['valid_from' => today()->subYear(), 'valid_to' => today()->subDay()]),
            PriceAgreement::factory()->active()->for($company)->create(['valid_from' => today()->addDay(), 'valid_to' => today()->addYear()]),
            PriceAgreement::factory()->for($company)->create(['valid_from' => today()->subDay(), 'valid_to' => today()->addYear()]),
            PriceAgreement::factory()->cancelled()->for($company)->create(['valid_from' => today()->subDay(), 'valid_to' => today()->addYear()]),
        ] as $agreement) {
            PriceAgreementItem::factory()->for($agreement)->for($this->product)->create(['price' => 900_000]);
        }

        $this->assertSame([1_300_000.0, PriceSource::PriceType], $this->resolve($company));
    }

    public function test_product_missing_from_the_agreement_falls_through_to_the_price_type(): void
    {
        $company = Company::factory()->create(['price_type_id' => $this->dealer->id]);
        $agreement = PriceAgreement::factory()->active()->for($company)->create(['valid_from' => today(), 'valid_to' => today()->addYear()]);
        PriceAgreementItem::factory()->for($agreement)->create();

        $resolved = app(PriceResolver::class)->resolve($company, $this->product, 1);

        $this->assertSame([1_300_000.0, PriceSource::PriceType], [$resolved->unitPrice, $resolved->source]);
        $this->assertSame($agreement->id, $resolved->priceAgreementId);
    }

    public function test_company_without_a_price_type_uses_the_default_type(): void
    {
        $retail = PriceType::factory()->create(['code' => 'retail', 'is_default' => true]);
        ProductPrice::factory()->for($this->product)->for($retail)->create(['price' => 1_450_000]);

        $this->assertSame([1_450_000.0, PriceSource::PriceType], $this->resolve(Company::factory()->create(['price_type_id' => null])));
    }

    public function test_base_price_when_no_agreement_or_typed_price_exists(): void
    {
        $company = Company::factory()->create(['price_type_id' => PriceType::factory()->create()->id]);

        $this->assertSame([1_500_000.0, PriceSource::Base], $this->resolve($company));
    }

    public function test_the_resolver_is_shared_within_a_request(): void
    {
        $this->assertSame(app(PriceResolver::class), app(PriceResolver::class));

        app()->forgetScopedInstances();
        $this->assertInstanceOf(PriceResolver::class, app(PriceResolver::class));
    }

    public function test_resolve_many_prices_every_line_with_one_price_type_query_and_keeps_the_keys(): void
    {
        $company = Company::factory()->create(['price_type_id' => $this->dealer->id]);
        $agreement = PriceAgreement::factory()->active()->for($company)->create(['valid_from' => today(), 'valid_to' => today()->addYear()]);
        PriceAgreementItem::factory()->for($agreement)->for($this->product)->create(['price' => 1_200_000]);

        $typed = Product::factory()->count(5)->create(['base_price' => 500_000])->each(
            fn (Product $product) => ProductPrice::factory()->for($product)->for($this->dealer)->create(['price' => 450_000]),
        );
        $baseOnly = Product::factory()->create(['base_price' => 77_000]);
        $resolver = new PriceResolver;
        $resolver->activeAgreement($company);

        $lines = [
            'a' => [$this->product, 1],
            'b' => [$this->product, 12],
            'c' => [$baseOnly, 3],
            ...$typed->mapWithKeys(fn (Product $product, int $index): array => ["t{$index}" => [$product, 2]])->all(),
        ];

        DB::enableQueryLog();
        $prices = $resolver->resolveMany($company, $lines);
        $queries = DB::getQueryLog();

        $this->assertCount(1, $queries, 'one product_prices query for all lines (the agreement was already loaded)');
        $this->assertSame(array_keys($lines), array_keys($prices));
        $this->assertSame([1_200_000.0, PriceSource::Agreement], [$prices['a']->unitPrice, $prices['a']->source]);
        // No quantity breaks (S8 decision 5): 12 pieces get the same agreed price as 1.
        $this->assertSame([1_200_000.0, PriceSource::Agreement], [$prices['b']->unitPrice, $prices['b']->source]);
        $this->assertSame([77_000.0, PriceSource::Base], [$prices['c']->unitPrice, $prices['c']->source]);
        $this->assertSame([450_000.0, PriceSource::PriceType], [$prices['t0']->unitPrice, $prices['t0']->source]);
        $this->assertSame($agreement->id, $prices['t4']->priceAgreementId);

        DB::flushQueryLog();
        $this->assertEquals($prices['t1'], $resolver->resolve($company, $typed[1], 2));
        $this->assertSame([], DB::getQueryLog(), 'already loaded prices are not queried again');
    }

    public function test_an_agreement_starting_or_ending_today_is_in_force(): void
    {
        $company = Company::factory()->create(['price_type_id' => $this->dealer->id]);
        $agreement = PriceAgreement::factory()->active()->for($company)->create(['valid_from' => today(), 'valid_to' => today()]);
        PriceAgreementItem::factory()->for($agreement)->for($this->product)->create(['price' => 999_000]);

        $this->assertSame([999_000.0, PriceSource::Agreement], $this->resolve($company));
        $this->assertNull((new PriceResolver)->activeAgreement($company, today()->addDay()));
        $this->assertNull((new PriceResolver)->activeAgreement($company, today()->subDay()));
    }
}
