<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class DocumentSequenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_numbers_are_sequential_per_document_type(): void
    {
        $date = Carbon::create(2026, 10, 15);

        $this->assertSame('ORD-2026-000001', DocumentSequence::next('order', $date));
        $this->assertSame('ORD-2026-000002', DocumentSequence::next('order', $date));
        $this->assertSame('OFR-2026-000001', DocumentSequence::next('offer', $date));
        $this->assertSame('ORD-2026-000003', DocumentSequence::next('order', $date));
    }

    public function test_numbering_restarts_each_year(): void
    {
        DocumentSequence::next('purchase_order', Carbon::create(2026, 12, 31));
        DocumentSequence::next('purchase_order', Carbon::create(2026, 12, 31));

        $this->assertSame('PO-2027-000001', DocumentSequence::next('purchase_order', Carbon::create(2027, 1, 1)));
        $this->assertDatabaseHas('document_sequences', ['document_type' => 'purchase_order', 'period' => 2026, 'last_number' => 2]);
        $this->assertDatabaseHas('document_sequences', ['document_type' => 'purchase_order', 'period' => 2027, 'last_number' => 1]);
    }

    public function test_it_continues_from_the_stored_counter(): void
    {
        DocumentSequence::create(['document_type' => 'client_invoice', 'period' => 2026, 'prefix' => 'INV', 'last_number' => 122]);

        $this->assertSame('INV-2026-000123', DocumentSequence::next('client_invoice', Carbon::create(2026, 3, 1)));
    }

    public function test_next_years_counters_can_be_prepared_ahead_idempotently(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 1, 3));
        DocumentSequence::create(['document_type' => 'order', 'period' => 2027, 'prefix' => 'ORD', 'last_number' => 4]);

        $this->artisan('documents:prepare-sequences')->expectsOutputToContain('Prepared 2027: '.(count(DocumentSequence::PREFIXES) - 1).' new counter(s).')->assertSuccessful();
        $this->artisan('documents:prepare-sequences', ['year' => 2027])->expectsOutputToContain('Prepared 2027: 0 new counter(s).')->assertSuccessful();

        $this->assertSame(count(DocumentSequence::PREFIXES), DocumentSequence::where('period', 2027)->count());
        $this->assertDatabaseHas('document_sequences', ['document_type' => 'order', 'period' => 2027, 'last_number' => 4]);
        $this->assertSame('OFR-2027-000001', DocumentSequence::next('offer', Carbon::create(2027, 1, 1)));
        $this->assertSame('ORD-2027-000005', DocumentSequence::next('order', Carbon::create(2027, 1, 1)));
    }

    public function test_an_offer_takes_its_number_after_its_lines_are_priced(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $operator = User::factory()->create()->assignRole('operator');
        $company = Company::factory()->create();
        $product = Product::factory()->create(['base_price' => 100_000]);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $offer = app(OfferWorkflow::class)->create($operator, ['company_id' => $company->id], [['product_id' => $product->id, 'qty' => 2]]);

        $firstSequenceQuery = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'document_sequences'));
        $lastPricingQuery = collect($queries)->keys()->filter(fn (int $index): bool => str_contains($queries[$index], 'product_prices') || str_contains($queries[$index], 'price_agreements'))->max();
        $this->assertGreaterThan($lastPricingQuery, $firstSequenceQuery);
        $this->assertMatchesRegularExpression('/^OFR-\d{4}-000001$/', $offer->number);
        $this->assertSame(200_000.0, (float) $offer->total);
        $this->assertCount(1, $offer->items);
    }

    public function test_an_unknown_document_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DocumentSequence::next('quote');
    }
}
