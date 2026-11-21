<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\DocumentHistoryEvent;
use App\Enums\ProductStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SyncState;
use App\Models\Product;
use App\Models\SupplierInvoice;
use App\Models\SupplierProductAlias;
use App\Services\Documents\SupplierProductAliases;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * S13 "line linking" (user, 2026-11-20): SKU → barcode → supplier_ref → the supplier's dictionary entry; a name is a
 * suggestion only; unlinked lines keep the invoice waiting; linking with "remember" relinks and re-evaluates every
 * waiting invoice of the supplier with the same text. A person editing a read value means no automatic approval.
 */
class SupplierProductAliasTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    private function aliases(): SupplierProductAliases
    {
        return app(SupplierProductAliases::class);
    }

    /**
     * A bot invoice whose line has no code, only the supplier's text.
     */
    private function textInvoice(string $text, float $qty, float $total, string $number): SupplierInvoice
    {
        return $this->fromBot([['', $qty, $total, ['sku' => null, 'name' => $text, 'raw_description' => $text]]], ['supplier_number' => $number]);
    }

    public function test_linking_order_ends_with_the_dictionary_and_a_name_is_only_a_suggestion(): void
    {
        $this->receivedPo();
        $this->printer->update(['barcode' => '4600000000017']);

        $byBarcode = $this->fromBot([['4600000000017', 1, 3_000_000]], ['supplier_number' => 'A-1']);
        $this->assertSame([], $this->invoices()->evaluate($byBarcode));
        $this->assertSame($this->printer->id, $byBarcode->refresh()->items->first()->product_id);

        $byName = $this->textInvoice('termoetiketka   58×40', 10, 100_000, 'A-2');
        $this->assertSame(['product_unlinked'], array_column($this->invoices()->evaluate($byName), 'code'));
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $byName->refresh()->status);
        $this->assertNull($byName->items->first()->product_id, 'An exact name is never linked automatically.');

        $row = $this->aliases()->unmatched()->sole();
        $this->assertSame([$this->supplier->id, 'termoetiketka 58×40', 1], [$row['company_id'], $row['key'], $row['lines']]);
        $this->assertTrue($row['suggestion']->is($this->labels));

        SupplierProductAlias::create(['company_id' => $this->supplier->id, 'key' => SupplierProductAlias::keyFor('Rulon 58x40 ML'), 'text' => 'Rulon 58x40 ML', 'product_id' => $this->labels->id]);
        $byAlias = $this->textInvoice('  RULON 58x40   ml ', 10, 100_000, 'A-3');
        $this->assertSame([], $this->invoices()->evaluate($byAlias));
        $this->assertSame(SupplierInvoiceStatus::Approved, $byAlias->refresh()->status);
    }

    public function test_unmatched_lines_are_grouped_by_supplier_and_text_with_counts(): void
    {
        $this->textInvoice('Zebra printer ZD-421', 1, 3_000_000, 'G-1');
        $this->textInvoice('zebra  printer zd-421', 1, 3_000_000, 'G-2');
        $this->textInvoice('Etiketka', 5, 50_000, 'G-3');

        $rows = $this->aliases()->unmatched();

        $this->assertSame([['zebra printer zd-421', 2, 2], ['etiketka', 1, 1]], $rows->map(fn (array $row): array => [$row['key'], $row['lines'], count($row['invoices'])])->all());
    }

    public function test_linking_with_remember_relinks_and_re_evaluates_every_waiting_invoice_of_the_supplier(): void
    {
        $this->receivedPo();
        $first = $this->textInvoice('Zebra printer ZD-421', 1, 3_000_000, 'R-1');
        $second = $this->textInvoice('ZEBRA printer zd-421', 1, 3_000_000, 'R-2');
        $this->invoices()->evaluate($first);
        $this->invoices()->evaluate($second);

        $result = $this->aliases()->linkLine($this->purchaser, $first->items()->sole(), $this->printer);

        $alias = $result['alias'];
        $this->assertSame(['zebra printer zd-421', 'Zebra printer ZD-421', $this->purchaser->id], [$alias->key, $alias->text, (int) $alias->created_by]);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $result['invoices']);

        foreach ([$first, $second] as $invoice) {
            $invoice->refresh();
            $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->status, 'Linking is not an edit: still automatic.');
            $this->assertTrue($invoice->auto_approved);
            $this->assertNull($invoice->edited_by);
            $this->assertSame(SyncState::Pending, $invoice->sync_state);
            $this->assertTrue($invoice->statusHistory()->where('event', DocumentHistoryEvent::Edited)->exists());
        }

        $this->assertCount(0, $this->aliases()->unmatched());
    }

    public function test_linking_without_remember_touches_only_that_line(): void
    {
        $first = $this->textInvoice('Etiketka 58', 5, 50_000, 'N-1');
        $second = $this->textInvoice('Etiketka 58', 5, 50_000, 'N-2');

        $result = $this->aliases()->linkLine($this->purchaser, $first->items()->sole(), $this->labels, remember: false);

        $this->assertNull($result['alias']);
        $this->assertSame(0, SupplierProductAlias::count());
        $this->assertSame($this->labels->id, $first->items()->sole()->product_id);
        $this->assertNull($second->items()->sole()->product_id);
    }

    public function test_purchase_manager_and_admin_manage_entries_and_changes_never_touch_approved_invoices(): void
    {
        $this->receivedPo();
        $invoice = $this->textInvoice('Rulon 58', 10, 100_000, 'E-1');
        $alias = $this->aliases()->linkLine($this->admin, $invoice->items()->sole(), $this->labels)['alias'];
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);

        foreach ([$this->finance, $this->operator] as $user) {
            try {
                $this->aliases()->linkLine($user, $invoice->items()->sole(), $this->printer);
                $this->fail('Only supplier-invoices.manage links lines.');
            } catch (AuthorizationException) {
            }

            try {
                $this->aliases()->delete($user, $alias);
                $this->fail('Only supplier-invoices.manage edits the dictionary.');
            } catch (AuthorizationException) {
            }
        }

        $other = Product::factory()->create();
        $this->aliases()->update($this->purchaser, $alias, $other);
        $this->assertSame($other->id, $alias->refresh()->product_id);
        $this->aliases()->delete($this->purchaser, $alias);

        $this->assertSame(0, SupplierProductAlias::count());
        $this->assertSame($this->labels->id, $invoice->items()->sole()->product_id, 'The approved invoice keeps its product.');
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
    }

    public function test_an_invoice_a_person_edited_is_never_approved_automatically(): void
    {
        $this->receivedPo();
        $invoice = $this->fromBot([['ML-58', 100, 1_000_000]], ['supplier_number' => 'P-1', 'supplier_date' => null]);
        $this->assertSame(['missing_date'], array_column($this->invoices()->evaluate($invoice), 'code'));

        $this->invoices()->update($invoice->refresh(), $this->purchaser, ['notes' => 'Ichki izoh']);
        $this->assertNull($invoice->refresh()->edited_by, 'A note is not a read value.');

        $this->invoices()->update($invoice, $this->purchaser, ['supplier_date' => today()->format('Y-m-d')]);
        $this->assertSame($this->purchaser->id, (int) $invoice->refresh()->edited_by);

        $this->assertSame(['edited_by_person'], array_column($this->invoices()->evaluate($invoice), 'code'));
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status, 'Clean but edited: waits for finance.');
        $this->assertFalse($invoice->auto_approved);

        $this->assertSame(SupplierInvoiceStatus::Approved, $this->invoices()->approve($invoice, $this->finance)->status, 'Finance approves it normally.');
    }

    public function test_same_lines_resaved_with_only_new_links_are_not_an_edit(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->fromBot([['ML-58', 100, 1_000_000]], ['supplier_number' => 'P-2', 'supplier_date' => null]);

        $this->invoices()->update($invoice, $this->purchaser, [], [[
            'purchase_order_item_id' => $po->items[1]->id, 'name' => 'Qator ML-58', 'qty' => 100, 'line_total' => 1_000_000, 'vat_rate' => 12,
        ]]);
        $this->assertNull($invoice->refresh()->edited_by);

        $this->invoices()->update($invoice, $this->purchaser, [], [[
            'purchase_order_item_id' => $po->items[1]->id, 'name' => 'Qator ML-58', 'qty' => 90, 'line_total' => 900_000, 'vat_rate' => 12,
        ]]);
        $this->assertSame($this->purchaser->id, (int) $invoice->refresh()->edited_by);
    }

    /**
     * pm, 2026-11-21: a dictionary entry pointing to an archived or deleted product is no match; the line goes to
     * Unmatched.
     */
    public function test_an_entry_pointing_to_an_archived_or_deleted_product_is_skipped(): void
    {
        $this->receivedPo();
        SupplierProductAlias::create(['company_id' => $this->supplier->id, 'key' => SupplierProductAlias::keyFor('Rulon 58x40 ML'), 'text' => 'Rulon 58x40 ML', 'product_id' => $this->labels->id]);
        $this->labels->update(['status' => ProductStatus::Archived]);

        $archived = $this->textInvoice('Rulon 58x40 ML', 10, 100_000, 'X-1');
        $this->assertSame(['product_unlinked'], array_column($this->invoices()->evaluate($archived), 'code'));
        $this->assertNull($archived->refresh()->items->first()->product_id);
        $this->assertSame(1, $this->aliases()->unmatched()->count());

        $this->labels->update(['status' => ProductStatus::Active]);
        $this->labels->delete();
        $deleted = $this->textInvoice('Rulon 58x40 ML', 10, 100_000, 'X-2');
        $this->assertSame(['product_unlinked'], array_column($this->invoices()->evaluate($deleted), 'code'));
    }
}
