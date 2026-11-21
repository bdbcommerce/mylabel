<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\SupplierInvoiceStatus;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Dictionary;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Index;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Show;
use App\Livewire\Crm\Purchasing\SupplierInvoices\Unmatched;
use App\Models\PurchaseOrder;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * QA (S13 Part C): commands forced past the UI per role, the being-read lock, foreign currency, preparer SoD with two
 * admins, the file route's leak surface and the investment tag.
 */
class SupplierInvoiceScreensQaTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    private ?PurchaseOrder $receivedOrder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    private function received(): PurchaseOrder
    {
        return $this->receivedOrder ??= $this->receivedPo();
    }

    private function needsReview(string $number = 'NR-1'): SupplierInvoice
    {
        $this->received();
        $invoice = $this->fromBot([['ZD421', 3, 9_000_000]], ['supplier_number' => $number]);
        $this->invoices()->evaluate($invoice);

        return $invoice->refresh();
    }

    private function cleanMatched(string $number = 'CM-1'): SupplierInvoice
    {
        $this->received();
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000]], ['supplier_number' => $number]);
        $this->invoices()->update($invoice, $this->purchaser, ['supplier_number' => $number.'X']);
        $this->invoices()->evaluate($invoice);

        return $invoice->refresh();
    }

    private function withExceptions(): SupplierInvoice
    {
        $invoice = $this->needsReview('EX-1');
        $this->invoices()->confirmMatch($invoice, $this->purchaser, 'Third unit later');

        return $invoice->refresh();
    }

    public function test_purchase_manager_cannot_force_approver_commands(): void
    {
        $clean = $this->cleanMatched();
        $page = Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $clean]);
        $page->call('approve')->assertForbidden();
        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $clean])->call('sendBack', 'x')->assertForbidden();
        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $clean])->call('approveAnyway', 'x', true)->assertForbidden();
        $this->assertSame(SupplierInvoiceStatus::Matched, $clean->refresh()->status);

        $ex = $this->withExceptions();
        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $ex])->call('approveAnyway', 'x', true)->assertForbidden();
        $this->assertSame(SupplierInvoiceStatus::Matched, $ex->refresh()->status);

        $open = $this->needsReview('NR-9');
        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $open])->call('reparse')->assertForbidden();
    }

    public function test_finance_cannot_force_editor_or_admin_commands(): void
    {
        $open = $this->needsReview();
        $before = $open->status;
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $open])->call('confirmMatch', 'x')->assertForbidden();
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $open])->call('markPrepayment', 'x')->assertForbidden();
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $open])->call('reparse')->assertForbidden();
        $this->assertSame($before, $open->refresh()->status);
        $this->assertFalse((bool) $open->is_prepayment);

        // Exceptions: finance may not approve (clean only), neither plainly nor "anyway".
        $ex = $this->withExceptions();
        $returned = Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $ex])->call('approve');
        $this->assertIsString($returned->effects['returns'][0] ?? null, 'Finance approve of an exceptions invoice must be refused.');
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $ex])->call('approveAnyway', 'x', true)->assertForbidden();
        $this->assertSame(SupplierInvoiceStatus::Matched, $ex->refresh()->status);

        $ex->forceFill(['goods_mismatch' => [['line' => 1]]])->save();
        Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $ex])->call('reviewDifferences', 'ok')->assertForbidden();
        $this->assertNotNull($ex->refresh()->goods_mismatch);
    }

    public function test_preparer_admin_cannot_approve_when_another_admin_exists(): void
    {
        User::factory()->create(['name' => 'Second Admin'])->assignRole('admin');
        $this->received();
        $invoice = $this->fromBot([['ZD421', 3, 9_000_000]], ['supplier_number' => 'AD-1']);
        $this->invoices()->evaluate($invoice);
        $this->invoices()->confirmMatch($invoice->refresh(), $this->admin, 'Admin matched it');

        Livewire::actingAs($this->admin)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSee('data-action="approve-anyway"', false)
            ->call('approveAnyway', 'mine', true)->assertReturned(__('supplier_invoices.errors.own_invoice'));
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);
    }

    public function test_being_read_refuses_confirm_prepayment_and_approve_but_allows_reject(): void
    {
        $invoice = $this->needsReview();
        $invoice->forceFill(['parse_state' => 'queued'])->save();

        $page = Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()]);
        $page->call('confirmMatch', 'comment');
        $this->assertIsString($page->effects['returns'][0] ?? null, 'Confirm while being read must be refused.');
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->refresh()->status);

        $page = Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice]);
        $page->call('markPrepayment', 'up front');
        $this->assertFalse((bool) $invoice->refresh()->is_prepayment, 'Prepayment while being read should be refused (spec §9.6).');

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->call('reject', 'other', 'chat photo')->assertReturned(null);
        $this->assertSame(SupplierInvoiceStatus::Rejected, $invoice->refresh()->status);
    }

    public function test_foreign_currency_is_never_approvable(): void
    {
        $this->received();
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000]], ['supplier_number' => 'FX-1', 'currency' => 'USD']);
        $this->invoices()->evaluate($invoice);
        $invoice->refresh();
        $this->assertNotSame(SupplierInvoiceStatus::Approved, $invoice->status);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice])->call('confirmMatch', 'x');
        $this->assertNotSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);

        // Forced into matched: still refused for finance and admin.
        $invoice->forceFill(['status' => SupplierInvoiceStatus::Matched, 'matched_by' => $this->purchaser->id, 'has_exceptions' => true])->save();
        $finance = Livewire::actingAs($this->finance)->test(Show::class, ['invoice' => $invoice->refresh()])->call('approve');
        $this->assertIsString($finance->effects['returns'][0] ?? null);
        $admin = Livewire::actingAs($this->admin)->test(Show::class, ['invoice' => $invoice->refresh()])->call('approveAnyway', 'force', true);
        $this->assertIsString($admin->effects['returns'][0] ?? null);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);

        Livewire::actingAs($this->purchaser)->test(Index::class)->call('toggleFilter', 'foreign')->assertSee($invoice->number);
    }

    public function test_other_roles_get_404_on_every_route_and_livewire_mount(): void
    {
        $invoice = $this->needsReview();
        $file = $invoice->files()->sole();

        foreach ([$this->operator, $this->salesManager, $this->technician, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.supplier-invoices.files.show', [$invoice, $file->id]))->assertNotFound();
            $this->actingAs($user)->getJson(route('crm.supplier-invoices.files.status', [$invoice, $file->id]))->assertNotFound();
            $this->actingAs($user)->get(route('crm.supplier-invoices.unmatched'))->assertForbidden();
            $this->actingAs($user)->get(route('crm.supplier-invoices.dictionary'))->assertForbidden();
            Livewire::actingAs($user)->test(Show::class, ['invoice' => $invoice])->assertNotFound();
            $this->assertArrayNotHasKey('supplier-invoices', app(NavBadges::class)->for($user));
        }

        Livewire::actingAs($this->finance)->test(Unmatched::class)->assertForbidden();
        Livewire::actingAs($this->finance)->test(Dictionary::class)->assertForbidden();
    }

    public function test_file_of_another_invoice_is_404_and_responses_carry_no_token_or_telegram_path(): void
    {
        config(['services.telegram.bot_token' => '123456:SECRET-TOKEN']);
        $first = $this->needsReview('F-1');
        $second = $this->needsReview('F-2');
        $otherFile = $second->files()->sole();

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('getFile')->andReturn(['file_path' => 'documents/file_9.pdf', 'file_size' => 10]);
        $bot->shouldReceive('downloadFile')->andReturn(Utils::streamFor('%PDF-1.4'));
        $this->app->instance(BotApi::class, $bot);

        $this->actingAs($this->purchaser)->getJson(route('crm.supplier-invoices.files.status', [$first, $otherFile->id]))->assertNotFound();

        $status = $this->actingAs($this->finance)->getJson(route('crm.supplier-invoices.files.status', [$second, $otherFile->id]))->assertOk();
        $this->assertStringNotContainsString('SECRET-TOKEN', $status->getContent());
        $this->assertStringNotContainsString('documents/file_9', $status->getContent());
        $this->assertStringNotContainsString('api.telegram.org', $status->getContent());

        $page = $this->actingAs($this->finance)->get(route('crm.supplier-invoices.show', $second))->assertOk();
        $this->assertStringNotContainsString('SECRET-TOKEN', $page->getContent());
        $this->assertStringNotContainsString('AgAC-file-1', $page->getContent(), 'Telegram file id must not reach the page.');
    }

    public function test_unsupported_mime_is_never_served_as_html(): void
    {
        $invoice = $this->needsReview();
        $file = $invoice->files()->sole();
        $file->forceFill(['mime' => 'text/html'])->save();
        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('getFile')->andReturn(['file_path' => 'documents/x.html', 'file_size' => 10]);
        $bot->shouldReceive('downloadFile')->andReturn(Utils::streamFor('<script>alert(1)</script>'));
        $this->app->instance(BotApi::class, $bot);

        $response = $this->actingAs($this->purchaser)->get(route('crm.supplier-invoices.files.show', [$invoice, $file->id]));
        $this->assertNotSame('text/html', strtolower((string) $response->headers->get('Content-Type')));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_investment_tag_never_shows_on_supplier_invoice_screens(): void
    {
        $invoice = $this->needsReview();
        $po = $invoice->items->first()->purchaseOrderItem->purchaseOrder;
        $agreement = \App\Models\InvestmentAgreement::factory()->create();
        $po->forceFill(['investment_agreement_id' => $agreement->id])->saveQuietly();

        foreach ([$this->admin, $this->finance, $this->purchaser] as $user) {
            $html = $this->actingAs($user)->get(route('crm.supplier-invoices.show', $invoice))->assertOk()->getContent();
            $this->assertStringNotContainsString($agreement->number, $html);
            $this->assertStringNotContainsString('data-investment', $html);
            $list = $this->actingAs($user)->get(route('crm.supplier-invoices'))->assertOk()->getContent();
            $this->assertStringNotContainsString($agreement->number, $list);
        }
    }

    public function test_line_dialog_refuses_an_archived_product_when_forced(): void
    {
        $this->received();
        $invoice = $this->fromBot([['', 2, 6_000_000, ['sku' => null, 'name' => 'Printer Zebra 421', 'raw_description' => 'Printer Zebra 421']]], ['supplier_number' => 'AR-1']);
        $this->invoices()->evaluate($invoice);
        $this->printer->update(['status' => \App\Enums\ProductStatus::Archived]);

        Livewire::actingAs($this->purchaser)->test(Show::class, ['invoice' => $invoice->refresh()])
            ->call('openLine', 0)->call('useSuggestion', $this->printer->id)->call('linkProduct');

        $this->assertNull($invoice->refresh()->items->first()->product_id, 'An archived product must not be linked (Unmatched and Dictionary refuse it).');
        $this->assertSame(0, \App\Models\SupplierProductAlias::query()->count());
    }

    public function test_exceptions_chip_lists_needs_review_invoices_with_mismatches(): void
    {
        $invoice = $this->needsReview('CH-1');
        $this->assertSame(\App\Enums\SupplierInvoiceStatus::NeedsReview, $invoice->status);

        // Spec §3.1: "Nomuvofiqlik (≥ 1 exception before approval, or unreviewed post-receipt differences)".
        $page = Livewire::actingAs($this->purchaser)->test(Index::class)->assertSee('data-flag="exceptions"', false);
        $page->call('toggleFilter', 'exceptions');
        $this->assertStringContainsString($invoice->number, $page->html(), 'Exceptions chip misses a needs-review invoice whose row shows "N nomuvofiqlik".');
    }

    public function test_pages_render_in_every_locale(): void
    {
        $invoice = $this->withExceptions();
        $this->cleanMatched();

        foreach (['uz', 'ru', 'en'] as $locale) {
            foreach ([$this->admin, $this->purchaser, $this->finance] as $user) {
                $user->forceFill(['locale' => $locale])->save();
                $this->actingAs($user)->get(route('crm.supplier-invoices'))->assertOk()->assertDontSee('supplier_invoices.');
                $this->actingAs($user)->get(route('crm.supplier-invoices.show', $invoice))->assertOk()->assertDontSee('supplier_invoices.');
            }

            foreach ([$this->admin, $this->purchaser] as $user) {
                $this->actingAs($user)->get(route('crm.supplier-invoices.unmatched'))->assertOk()->assertDontSee('supplier_invoices.');
                $this->actingAs($user)->get(route('crm.supplier-invoices.dictionary'))->assertOk()->assertDontSee('supplier_invoices.');
            }
        }
    }
}
