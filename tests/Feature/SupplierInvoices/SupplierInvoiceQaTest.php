<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\SupplierInvoiceStatus;
use App\Models\Product;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\SupplierProductAliases;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * QA additions for S13 Part A: totals tolerance, currency, VAT, SoD with several preparers, direct calls by roles
 * without the permission.
 */
class SupplierInvoiceQaTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();
        Queue::fake();
    }

    public function test_declared_total_may_differ_by_one_sum_per_line_only(): void
    {
        $this->receivedPo();
        $lines = [['ML-58', 50, 500_000], ['ML-58', 50, 500_000]];

        $within = $this->fromBot($lines, ['declared_total' => 1_000_002]);
        $this->assertNotContains('totals_mismatch', array_column($this->invoices()->cleanChecks($within), 'code'));

        $over = $this->fromBot($lines, ['declared_total' => 1_000_003, 'supplier_number' => 'T-2']);
        $this->assertContains('totals_mismatch', array_column($this->invoices()->cleanChecks($over), 'code'));
    }

    public function test_foreign_currency_is_stored_but_never_approvable_even_anyway(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]], ['currency' => 'USD', 'exchange_rate' => 12_800]);

        $this->assertSame('USD', $invoice->currency);
        $this->assertEquals(12_800, $invoice->exchange_rate);
        $this->assertContains('foreign_currency', array_column($this->invoices()->cleanChecks($invoice), 'code'));

        $this->expectException(TransitionNotAllowed::class);
        $this->invoices()->confirmMatch($invoice, $this->purchaser, 'x');
    }

    public function test_vat_rate_differing_from_the_po_is_an_exception(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000, ['vat_rate' => 0]]]);

        $this->assertContains('vat_rate', array_column($this->invoices()->cleanChecks($invoice), 'code'));
        $matched = $this->invoices()->confirmMatch($invoice, $this->purchaser, 'QQSsiz keldi');

        try {
            $this->invoices()->approve($matched, $this->finance);
            $this->fail('Finance approves clean invoices only.');
        } catch (TransitionNotAllowed) {
        }

        User::factory()->create()->assignRole('admin');
        $this->assertSame(SupplierInvoiceStatus::Approved, $this->invoices()->approveAnyway($matched, $this->admin, 'Kelishilgan')->status);
    }

    public function test_an_earlier_editor_is_still_a_preparer(): void
    {
        User::factory()->create()->assignRole('admin');
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]]);

        $this->invoices()->update($invoice, $this->admin, ['supplier_number' => '1452-A']);
        $this->invoices()->update($invoice->refresh(), $this->purchaser, ['supplier_number' => '1452-B']);
        $matched = $this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser);

        $this->assertFalse($this->admin->can('approve', $matched), 'The admin edited a read value, so it never approves it (not the sole admin).');
    }

    public function test_finance_and_others_cannot_create_link_or_confirm_by_direct_call(): void
    {
        $po = $this->receivedPo();
        $invoice = $this->keyedIn($po, [[1, 100, 1_000_000]]);

        foreach ([$this->finance, $this->operator, $this->salesManager, $this->courier] as $user) {
            foreach ([
                fn () => $this->invoices()->create($user, $this->header(), []),
                fn () => $this->invoices()->confirmMatch($invoice, $user),
                fn () => $this->invoices()->markPrepayment($invoice, $user, 'x'),
                fn () => app(SupplierProductAliases::class)->linkLine($user, $invoice->items()->first(), Product::query()->first()),
            ] as $index => $action) {
                try {
                    $action();
                    $this->fail("{$user->getRoleNames()->first()} action {$index} must be refused.");
                } catch (AuthorizationException) {
                }
            }
        }

        foreach ([$this->operator, $this->salesManager, $this->technician, $this->courier] as $user) {
            $this->assertFalse($user->can('viewAny', SupplierInvoice::class));
        }
    }

    public function test_the_same_number_in_another_year_is_not_a_duplicate(): void
    {
        $po = $this->receivedPo();
        $first = $this->keyedIn($po, [[1, 10, 100_000]], ['supplier_date' => today()->subYear()->format('Y-m-d')]);
        $second = $this->keyedIn($po, [[1, 10, 100_000]]);

        $this->assertNull($second->duplicate_of_id);
        $this->assertNotContains('duplicate', array_column($this->invoices()->cleanChecks($second), 'code'));

        $third = $this->keyedIn($po, [[1, 10, 100_000]], ['supplier_number' => ' 14 52 ']);
        $this->assertSame($second->id, $third->duplicate_of_id, 'Spaces and case ignored.');
        $this->assertNotSame($first->id, $third->duplicate_of_id);
    }

    public function test_a_matcher_sent_back_is_still_a_preparer(): void
    {
        User::factory()->create()->assignRole('admin');
        $po = $this->receivedPo();
        $invoice = $this->fromBot([['ML-58', 100, 1_100_000]]);
        $this->invoices()->evaluate($invoice);
        $invoice->refresh();
        if ($invoice->status === SupplierInvoiceStatus::Approved) {
            $this->markTestSkipped('auto-approved');
        }
        $matched = $this->invoices()->confirmMatch($invoice, $this->admin, 'ok');
        $this->invoices()->sendBack($matched, $this->finance, 'Qayta tekshiring');
        $again = $this->invoices()->confirmMatch($invoice->refresh(), $this->purchaser->fresh(), 'ok');

        $this->assertFalse($this->admin->can('approveAnyway', $again) || $this->admin->can('approve', $again), 'The admin confirmed the match earlier.');
    }
}
