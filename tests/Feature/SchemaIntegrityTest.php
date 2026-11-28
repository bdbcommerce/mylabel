<?php

namespace Tests\Feature;

use App\Models\DeliveryItem;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Task;
use App\Models\Tender;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Schema-level guarantees that application code relies on: stable morph
 * aliases, the explicit 1C/CRM column split on products, and DB-enforced
 * uniqueness where a duplicate would corrupt derived quantities.
 */
class SchemaIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_model_has_a_morph_alias(): void
    {
        $modelClasses = collect(glob(app_path('Models/*.php')))
            ->map(fn (string $path): string => 'App\\Models\\'.basename($path, '.php'))
            ->sort()
            ->values()
            ->all();

        $mappedClasses = collect(Relation::morphMap())->values()->sort()->values()->all();

        $this->assertSame($modelClasses, $mappedClasses);
        $this->assertTrue(Relation::requiresMorphMap());
    }

    public function test_polymorphic_columns_store_the_alias_not_the_class_name(): void
    {
        $order = Order::factory()->create();
        $order->statusHistory()->create(['to_status' => 'new', 'source' => 'user']);

        $this->assertSame('order', DocumentStatusHistory::sole()->documentable_type);
        $this->assertTrue(DocumentStatusHistory::sole()->documentable->is($order));

        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('admin');

        $this->assertSame('user', DB::table('model_has_roles')->where('model_id', $user->id)->value('model_type'));
    }

    public function test_product_columns_are_split_between_1c_and_the_crm_without_overlap(): void
    {
        $owned = array_merge(Product::ONE_C_OWNED_COLUMNS, Product::CRM_OWNED_COLUMNS, Product::SYNC_BOOKKEEPING_COLUMNS);

        $this->assertSame([], array_intersect(Product::ONE_C_OWNED_COLUMNS, Product::CRM_OWNED_COLUMNS));
        $this->assertSame(count($owned), count(array_unique($owned)));

        $columns = array_diff(Schema::getColumnListing('products'), ['id', 'created_at', 'updated_at', 'deleted_at']);

        $this->assertEqualsCanonicalizing(
            array_values($columns),
            $owned,
            'Every products column must be classified as 1C-owned, CRM-owned or sync bookkeeping.',
        );
    }

    public function test_a_delivery_cannot_list_the_same_order_line_twice(): void
    {
        $line = DeliveryItem::factory()->create();

        $this->expectException(QueryException::class);

        DeliveryItem::factory()->create([
            'delivery_id' => $line->delivery_id,
            'order_item_id' => $line->order_item_id,
            'line_no' => 2,
        ]);
    }

    public function test_sku_and_slug_are_unique_at_the_database_level(): void
    {
        $product = Product::factory()->create();

        $this->assertThrows(
            fn () => Product::factory()->create(['sku' => $product->sku]),
            QueryException::class,
        );
        $this->assertThrows(
            fn () => Product::factory()->create(['slug' => $product->slug]),
            QueryException::class,
        );
    }

    /**
     * S15: a tender needs its deadline and holds one offer (an offer is the bid of one tender); a task needs its due.
     */
    public function test_tender_deadline_task_due_and_one_tender_per_offer_are_enforced_by_the_database(): void
    {
        $this->assertThrows(fn () => Tender::factory()->create(['deadline_at' => null]), QueryException::class);
        $this->assertThrows(fn () => Task::factory()->create(['due_at' => null]), QueryException::class);

        $offer = Offer::factory()->create();
        Tender::factory()->forOffer($offer)->create();
        $this->assertThrows(fn () => Tender::factory()->forOffer($offer)->create(), QueryException::class);
    }
}
