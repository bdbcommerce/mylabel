<?php

namespace Tests\Feature\Documents;

use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\Product;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CustomerLink\CustomerLinkFixtures;
use Tests\TestCase;

/**
 * Template Price / Amount columns incl. VAT, excl. VAT or both (user, 2026-10-24) on the CRM print + PDF, the
 * customer page and its PDF. Excl. values are display only: unit price × 100 / (100 + rate), and line_total −
 * vat_amount, whole sum half up.
 */
class OfferVatDisplayTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    private Product $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
        $this->service = Product::factory()->create(['sku' => 'SRV-SETUP', 'name' => 'Printer setup', 'base_price' => 250_000, 'vat_rate' => 0]);
    }

    /**
     * Two lines: 10 × 1 290 000 at 12% with 5% off (12 255 000, VAT 1 313 036), 2 × 250 000 at 0% (500 000).
     */
    private function mixedRateOffer(): Offer
    {
        $workflow = app(OfferWorkflow::class);
        $offer = $workflow->create($this->operator, ['company_id' => $this->company->id, 'language' => 'en'], [
            ['product_id' => $this->product->id, 'qty' => 10, 'discount_pct' => 5],
            ['product_id' => $this->service->id, 'qty' => 2],
        ]);

        return $workflow->send($offer, $this->operator)->fresh();
    }

    private function useVatDisplay(string $price, string $amount, array $toggles = []): void
    {
        $this->template->forceFill(['columns' => [...OfferTemplate::COLUMNS, ...$toggles, 'price_vat' => $price, 'amount_vat' => $amount]])->save();
    }

    /**
     * @return list<string>
     */
    private function lineColumns(Offer $offer): array
    {
        return OfferDocument::inLanguage($offer, fn (): array => OfferDocument::data($offer->fresh())['lineColumns']);
    }

    public function test_a_template_without_the_settings_prints_prices_and_amounts_incl_vat_as_before(): void
    {
        foreach ([OfferTemplate::COLUMNS, null] as $columns) {
            $this->template->forceFill(['columns' => $columns])->save();
            $offer = $this->mixedRateOffer();

            $this->assertSame(['n', 'sku', 'name', 'unit', 'qty', 'price', 'discount', 'sum'], $this->lineColumns($offer));
            $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()
                ->assertSee(['data-line-columns="n,sku,name,unit,qty,price,discount,sum"', 'Price incl. VAT, UZS', 'Amount incl. VAT, UZS'], false)
                ->assertDontSee(['excl. VAT, UZS', 'class="d-lines d-wide"'], false);
            $this->get($this->linkUrl($offer))->assertOk()->assertSee('Prices incl. VAT, UZS');
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3: list<string>, 4: list<string>}>
     */
    public static function modes(): array
    {
        return [
            'price excl' => ['excl', 'incl', ['n', 'sku', 'name', 'unit', 'qty', 'price_excl', 'discount', 'sum'], ['Price excl. VAT, UZS', 'Amount incl. VAT, UZS'], ['Price incl. VAT, UZS', 'Amount excl. VAT, UZS']],
            'price both' => ['both', 'incl', ['n', 'sku', 'name', 'unit', 'qty', 'price_excl', 'price', 'discount', 'sum'], ['Price excl. VAT, UZS', 'Price incl. VAT, UZS', 'Amount incl. VAT, UZS'], ['Amount excl. VAT, UZS']],
            'amount excl' => ['incl', 'excl', ['n', 'sku', 'name', 'unit', 'qty', 'price', 'discount', 'sum_excl'], ['Price incl. VAT, UZS', 'Amount excl. VAT, UZS'], ['Price excl. VAT, UZS', 'Amount incl. VAT, UZS']],
            'amount both' => ['incl', 'both', ['n', 'sku', 'name', 'unit', 'qty', 'price', 'discount', 'sum_excl', 'sum'], ['Price incl. VAT, UZS', 'Amount excl. VAT, UZS', 'Amount incl. VAT, UZS'], ['Price excl. VAT, UZS']],
            'both excl' => ['excl', 'excl', ['n', 'sku', 'name', 'unit', 'qty', 'price_excl', 'discount', 'sum_excl'], ['Price excl. VAT, UZS', 'Amount excl. VAT, UZS'], ['Price incl. VAT, UZS', 'Amount incl. VAT, UZS']],
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $headers
     * @param  list<string>  $absentHeaders
     */
    #[DataProvider('modes')]
    public function test_each_mode_sets_the_columns_of_the_crm_print_and_pdf_and_the_customer_page(string $price, string $amount, array $columns, array $headers, array $absentHeaders): void
    {
        $this->useVatDisplay($price, $amount);
        $offer = $this->mixedRateOffer();
        $marker = 'data-line-columns="'.implode(',', $columns).'"';

        $this->assertSame($columns, $this->lineColumns($offer));
        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()
            ->assertSee([$marker, ...$headers], false)->assertDontSee($absentHeaders, false);
        $this->actingAs($this->operator)->get(route('crm.offers.pdf', $offer))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        auth()->logout();
        $this->get($this->linkUrl($offer))->assertOk()->assertSee([$marker, ...$headers], false);
        $this->get($this->linkUrl($offer, '/pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_excl_values_round_half_up_per_line_with_mixed_rates_and_add_up_to_the_subtotal(): void
    {
        $this->useVatDisplay('both', 'both', ['vat' => true]);
        $offer = $this->mixedRateOffer();
        $money = fn (float|int $amount): string => OfferDocument::money($amount);

        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()
            ->assertSee('data-line-columns="n,sku,name,unit,qty,price_excl,price,discount,sum_excl,sum,vat"', false)
            ->assertSee('class="d-lines d-wide"', false)
            // 12%: 1 290 000 × 100 / 112 = 1 151 785.71 → 1 151 786; 12 255 000 − 1 313 036 = 10 941 964.
            ->assertSeeInOrder([$money(1_151_786), $money(1_290_000), '5%', $money(10_941_964), $money(12_255_000), $money(1_313_036)], false)
            // 0%: excl. = incl.
            ->assertSeeInOrder(['SRV-SETUP', $money(250_000), $money(250_000), '—', $money(500_000), $money(500_000)], false);

        $netTotal = $offer->items->sum(fn ($item): float => DocumentTotals::netLineTotal($item->line_total, $item->vat_amount));
        $this->assertSame((float) $offer->subtotal, $netTotal);
        $this->assertSame(11_441_964.0, $netTotal);
    }

    /**
     * Exact .5 boundaries (QA, 2026-10-24): 14 × 100 / 112 = 12.5 → 13 and 2 800 014 × 100 / 112 = 2 500 012.5 →
     * 2 500 013 (unit price); a 14 sum line has VAT 1.5 → 2, so its excl. amount is 12. Lines still add up to the
     * subtotal, and a 0% line prints excl. = incl.
     */
    public function test_excl_values_round_exact_halves_up_and_the_excl_amounts_add_up_to_the_subtotal(): void
    {
        $this->useVatDisplay('both', 'both', ['vat' => true]);
        $cheap = Product::factory()->create(['sku' => 'QA-HALF-14', 'base_price' => 14, 'vat_rate' => 12]);
        $large = Product::factory()->create(['sku' => 'QA-HALF-BIG', 'base_price' => 2_800_014, 'vat_rate' => 12]);
        $workflow = app(OfferWorkflow::class);
        $offer = $workflow->send($workflow->create($this->operator, ['company_id' => $this->company->id, 'language' => 'en'], [
            ['product_id' => $cheap->id, 'qty' => 1],
            ['product_id' => $large->id, 'qty' => 3],
            ['product_id' => $this->service->id, 'qty' => 1],
        ]), $this->operator)->fresh();
        $money = fn (float|int $amount): string => OfferDocument::money($amount);

        $this->assertSame([2.0, 900_005.0, 0.0], $offer->items->map(fn ($item): float => (float) $item->vat_amount)->all());
        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()
            ->assertSeeInOrder(['QA-HALF-14', $money(13), $money(14), $money(12), $money(14), $money(2)], false)
            // 8 400 042 × 12 / 112 = 900 004.5 → 900 005; 8 400 042 − 900 005 = 7 500 037.
            ->assertSeeInOrder(['QA-HALF-BIG', $money(2_500_013), $money(2_800_014), $money(7_500_037), $money(8_400_042), $money(900_005)], false)
            ->assertSeeInOrder(['SRV-SETUP', $money(250_000), $money(250_000), $money(250_000), $money(250_000)], false);

        $netTotal = $offer->items->sum(fn ($item): float => DocumentTotals::netLineTotal($item->line_total, $item->vat_amount));
        $this->assertSame((float) $offer->subtotal, $netTotal);
        $this->assertSame(7_750_049.0, $netTotal);
    }

    public function test_the_phone_layout_shows_excl_values_only_for_an_excl_only_column_and_says_so(): void
    {
        $money = fn (float|int $amount): string => OfferDocument::money($amount);

        $this->useVatDisplay('excl', 'excl');
        $this->get($this->linkUrl($this->mixedRateOffer()))->assertOk()
            ->assertSee('Prices excl. VAT, UZS')
            ->assertSeeInOrder(['<tr data-line>', $money(1_151_786), '5%', $money(10_941_964)], false);

        $this->useVatDisplay('excl', 'both');
        $this->get($this->linkUrl($this->mixedRateOffer()))->assertOk()->assertSee('Price excl. VAT, total incl. VAT, UZS');

        $this->useVatDisplay('both', 'excl');
        $this->get($this->linkUrl($this->mixedRateOffer()))->assertOk()->assertSee('Price incl. VAT, total excl. VAT, UZS');
    }

    public function test_column_headers_are_translated(): void
    {
        $this->useVatDisplay('both', 'both');

        foreach (['uz' => ['Narxi (QQSsiz), soʻm', 'Summa (QQSsiz), soʻm'], 'ru' => ['Цена без НДС, сум', 'Сумма без НДС, сум']] as $language => $headers) {
            $offer = $this->sentOffer(['language' => $language]);
            $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()->assertSee($headers);
        }
    }

    public function test_an_unknown_stored_value_falls_back_to_incl_vat(): void
    {
        $this->template->forceFill(['columns' => [...OfferTemplate::COLUMNS, 'price_vat' => 'gross', 'amount_vat' => true]])->save();

        $this->assertSame('incl', $this->template->fresh()->vatDisplay('price_vat')->value);
        $this->assertSame('incl', $this->template->fresh()->vatDisplay('amount_vat')->value);
    }
}
