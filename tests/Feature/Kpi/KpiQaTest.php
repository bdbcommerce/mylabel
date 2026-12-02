<?php

namespace Tests\Feature\Kpi;

use App\Enums\ClientInvoiceStatus;
use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ClientInvoice;
use App\Models\KpiEntry;
use App\Models\KpiExportLog;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\KpiSource;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiPlans;
use App\Services\Kpi\KpiReconciler;
use App\Services\Kpi\KpiScoring;
use App\Services\Payments\PaymentAllocations;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Payments\PaymentFixtures;
use Tests\Feature\ServiceTickets\ServiceFixtures;
use Tests\TestCase;

/**
 * S15a part 1 — independent QA probes (qa-tester, 2026-12-02), through the real workflows, the 1C payments importer and
 * the after-commit evaluation job. Tests named test_defect_* document defects reported to the developer.
 */
class KpiQaTest extends TestCase
{
    use KpiFixtures, PaymentFixtures, RefreshDatabase, ServiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpService();
        $this->fakeQueueButKpi();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', config('app.timezone')));
    }

    private function paidOrder(): Order
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->pay($this->issuedInvoice($this->deliver($order, $this->printer, 1)));

        return $order->fresh();
    }

    private function ticketInvoice(): ClientInvoice
    {
        $ready = $this->service()->workDone($this->approvedRepair()->fresh(), $this->technician, ['resolution' => 'repaired']);

        return $this->workflow()->issue($this->workflow()->createForServiceTicket($ready->fresh(), $this->finance), $this->finance);
    }

    public function test_1c_lowered_amount_takes_back_one_invoice_of_an_order_and_a_new_1c_payment_brings_it_back_then_a_full_cancel_reopens_as_a_new_streak(): void
    {
        $this->annualClient->update(['external_1c_id' => 'C-1']);
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 2]]);
        $first = $this->issuedInvoice($this->deliver($order, $this->printer, 1));
        $second = $this->issuedInvoice($this->deliver($order->fresh(), $this->printer, 1));
        $purpose = "{$first->number} {$second->number}";

        $this->import([$this->record('Q1', 13_800_000, ['purpose' => $purpose])]);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $plus = $this->ledger()->sole();
        $this->assertEquals(13_800_000, (float) $plus->amount);
        $this->assertEquals((float) $first->subtotal + (float) $second->subtotal, (float) $plus->amount_net);
        $this->assertSame($this->salesManager->id, $plus->user_id);
        $this->assertNull($plus->caused_by, '1C matched it, not a person.');
        $this->assertFalse($plus->self_caused);

        // The same 1C record again: nothing.
        $this->import([$this->record('Q1', 13_800_000, ['purpose' => $purpose])]);
        $this->assertCount(1, $this->ledger());

        // 1C lowers the payment: the newest allocation leaves, only that amount is taken back (D1).
        $this->import([$this->record('Q1', 10_000_000, ['purpose' => $purpose])]);
        $minus = $this->ledger()->last();
        $this->assertEquals(-6_900_000, (float) $minus->amount);
        $this->assertSame(KpiEntryKind::Reversal, $minus->kind);
        $this->assertSame(KpiCause::OneCLowered, $minus->cause);
        $this->assertSame($this->salesManager->id, $minus->user_id);
        $this->assertSame('Aziza Karimova', $minus->user_name);
        $this->assertNull($minus->caused_by);
        $this->assertSame($plus->id, $minus->reverses_entry_id);
        $this->assertSame('2026-12', $minus->period);
        $this->assertSame(KpiPeriodReason::PlusMonth, $minus->reason);

        // A new 1C payment for the unpaid invoice: repaid, same streak, same user.
        $unpaid = collect([$first, $second])->first(fn (ClientInvoice $invoice): bool => $invoice->fresh()->status !== ClientInvoiceStatus::Paid);
        $this->import([$this->record('Q2', 6_900_000, ['purpose' => $unpaid->number])]);
        $repaid = $this->ledger()->last();
        $this->assertSame(KpiEntryKind::Repaid, $repaid->kind);
        $this->assertEquals(6_900_000, (float) $repaid->amount);
        $this->assertSame(1, $repaid->streak);
        $this->assertSame($this->salesManager->id, $repaid->user_id);
        $this->assertSame($minus->id, $repaid->reverses_entry_id);
        $this->assertEquals((float) $first->subtotal + (float) $second->subtotal, (float) KpiEntry::query()->sum('amount_net'), 'Net returns to the invoices’ subtotals exactly.');

        // 1C cancels both payments: back to 0, the streak ends.
        $this->import([
            $this->record('Q1', 10_000_000, ['purpose' => $purpose, 'status' => 'deleted']),
            $this->record('Q2', 6_900_000, ['purpose' => $unpaid->number, 'status' => 'deleted']),
        ]);
        $this->assertEquals(0, (float) KpiEntry::query()->sum('amount'));
        $this->assertEquals(0, (float) KpiEntry::query()->sum('amount_net'));
        $this->assertEquals(0, (float) KpiSource::query()->sole()->counted_amount);
        $this->assertSame(KpiCause::OneCCancelled, $this->ledger()->last()->cause);

        // Half paid again: no streak, not fully paid → nothing. Fully paid: a new streak, never a "new client" again.
        $this->import([$this->record('Q3', 6_900_000, ['purpose' => $first->number])]);
        $this->assertEquals(0, (float) KpiEntry::query()->sum('amount'), 'The first plus of a streak needs the order fully paid.');
        $this->import([$this->record('Q4', 6_900_000, ['purpose' => $second->number])]);
        $again = $this->ledger()->last();
        $this->assertSame(KpiEntryKind::FullyPaid, $again->kind);
        $this->assertEquals(13_800_000, (float) $again->amount);
        $this->assertSame(2, $again->streak);
        $this->assertFalse($again->new_client);
        $this->assertSame(range(1, $this->ledger()->count()), $this->ledger()->pluck('seq')->all());

        // Reconcile and backfill after the hooks: nothing more.
        $rows = KpiEntry::count();
        app(KpiReconciler::class)->dirty();
        $this->artisan('kpi:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame($rows, KpiEntry::count());
    }

    public function test_a_pending_1c_payment_counts_nothing_until_1c_posts_it_and_unposting_takes_it_back(): void
    {
        $this->annualClient->update(['external_1c_id' => 'C-1']);
        $invoice = $this->issued();

        $this->import([$this->record('P1', 6_900_000, ['purpose' => $invoice->number, 'status' => 'unposted'])]);
        $this->assertSame(PaymentStatus::Pending, $this->paymentByOneC('P1')->status);
        $this->assertCount(0, $this->ledger());

        $this->import([$this->record('P1', 6_900_000, ['purpose' => $invoice->number])]);
        $this->assertEquals([6_900_000.0], $this->amounts());

        $this->import([$this->record('P1', 6_900_000, ['purpose' => $invoice->number, 'status' => 'unposted'])]);
        $this->assertEquals([6_900_000.0, -6_900_000.0], $this->amounts());
        $this->assertNull($this->ledger()->last()->caused_by);
    }

    public function test_a_bank_date_after_the_event_day_puts_the_plus_in_the_event_month_m4(): void
    {
        $invoice = $this->issued();

        $this->pay($invoice, bankAt: CarbonImmutable::parse('2027-01-15 10:00', config('app.timezone')));

        $entry = $this->ledger()->sole();
        $this->assertSame('2026-12', $entry->period);
        $this->assertSame(KpiPeriodReason::EventMonth, $entry->reason);
        $this->assertSame('2027-01-15', $entry->bank_date->toDateString(), 'The bank date used is kept on the row.');
    }

    public function test_d1_partial_unpayment_net_is_pro_rata_and_returns_exactly(): void
    {
        $invoice = $this->issued();
        $this->pay($invoice, 5_000_000);
        $this->assertCount(0, $this->ledger(), 'Partly paid: not counted.');
        $part = $this->pay($invoice, 1_900_000);

        $this->removeAllocations($part);
        $minus = $this->ledger()->last();
        $this->assertEquals(-1_900_000, (float) $minus->amount);
        $this->assertEqualsWithDelta(-1_900_000 * 100 / 112, (float) $minus->amount_net, 1.0);

        $this->pay($invoice, 1_900_000);
        $this->assertEquals((float) $invoice->subtotal, (float) KpiEntry::query()->sum('amount_net'));
        $this->assertEquals((float) $invoice->subtotal, (float) KpiSource::query()->sole()->counted_net);
        $this->assertEquals(6_900_000, (float) KpiSource::query()->sole()->counted_amount);
    }

    public function test_a_ticket_invoice_is_service_revenue_for_the_technician_only_and_never_a_new_paying_client(): void
    {
        $invoice = $this->ticketInvoice();
        $this->assertSame($this->annualClient->manager_id, $this->salesManager->id);
        $payment = $this->pay($invoice);

        $entry = $this->ledger()->sole();
        $this->assertSame(KpiCode::ServiceRevenue, $entry->kpi_code);
        $this->assertSame($this->technician->id, $entry->user_id);
        $this->assertSame('Bekzod Toʻrayev', $entry->user_name);
        $this->assertFalse($entry->new_client);
        $this->assertSame((new ClientInvoice)->getMorphClass(), $entry->source_type);
        $scoring = app(KpiScoring::class);
        $this->assertSame([], $scoring->newPayingClients('2026-12'));

        // The client's first paid ORDER still makes it a new paying client for the sales manager.
        $this->paidOrder();
        $orderRow = $this->ledger()->last();
        $this->assertSame(KpiCode::SalesRevenue, $orderRow->kpi_code);
        $this->assertTrue($orderRow->new_client);
        $this->assertSame([$this->salesManager->id => [$this->annualClient->id]], $scoring->newPayingClients('2026-12'));

        $report = $scoring->compute('2026-12');
        $manager = collect($report['people'])->firstWhere('user_id', $this->salesManager->id);
        $technician = collect($report['people'])->firstWhere('user_id', $this->technician->id);
        $this->assertEquals(6_900_000, $manager['kpis']['sales_revenue']['fact']);
        $this->assertArrayNotHasKey('service_revenue', $manager['kpis']);
        $this->assertSame(['service_revenue'], array_keys($technician['kpis']));
        $this->assertEquals((float) $invoice->total, $technician['kpis']['service_revenue']['fact']);
        $this->assertNull($technician['total']);
        $this->assertEquals(6_900_000, $report['company']['sales']);
        $this->assertEquals((float) $invoice->total, $report['company']['service']);
        $this->assertEquals(6_900_000 + (float) $invoice->total, $report['company']['fact']);

        // Un-paid: the minus goes to the technician.
        $this->removeAllocations($payment);
        $minus = $this->ledger()->last();
        $this->assertSame(KpiCode::ServiceRevenue, $minus->kpi_code);
        $this->assertSame($this->technician->id, $minus->user_id);
        $this->assertEquals(-(float) $invoice->total, (float) $minus->amount);
    }

    public function test_an_operator_who_is_the_orders_manager_gets_a_fact_row_without_score_or_total(): void
    {
        $this->annualClient->update(['manager_id' => null]);
        $order = $this->paidOrder();
        $this->assertSame($this->operator->id, $order->manager_id, 'No client manager: the creator.');

        $entry = $this->ledger()->sole();
        $this->assertSame($this->operator->id, $entry->user_id);
        $this->assertSame('Olga Operator', $entry->user_name);

        $person = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->operator->id);
        $this->assertEquals(6_900_000, $person['kpis']['sales_revenue']['fact']);
        $this->assertSame('plain', $person['kpis']['sales_revenue']['mode']);
        $this->assertNull($person['total']);
        $this->assertSame(1, KpiEntry::query()->visibleTo($this->operator)->count());
        $this->assertSame(0, KpiEntry::query()->visibleTo($this->salesManager)->count());
    }

    public function test_visibility_for_every_staff_role_and_a_customer(): void
    {
        $this->paidOrder();
        $unassigned = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $unassigned->forceFill(['manager_id' => null])->save();
        $this->pay($this->issuedInvoice($this->deliver($unassigned, $this->printer, 1)));
        $this->pay($this->ticketInvoice());
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 10_000_000, 'Reja');
        app(KpiPlans::class)->set($this->admin, null, KpiCode::CompanyRevenue, '2026-12', 50_000_000, 'Reja');
        $this->assertCount(3, $this->ledger());
        $scoring = app(KpiScoring::class);

        $expected = [
            'admin' => [$this->admin, 3, true],
            'finance' => [$this->finance, 3, true],
            'sales-manager' => [$this->salesManager, 1, false],
            'other sales-manager' => [$this->otherManager, 0, false],
            'operator' => [$this->operator, 0, false],
            'delivery' => [$this->courier, 0, false],
            'technical-service' => [$this->technician, 1, false],
            'other technician' => [$this->otherTechnician, 0, false],
            'purchase-manager' => [$this->purchaser, 0, false],
        ];

        foreach ($expected as $label => [$user, $rows, $all]) {
            $this->assertTrue($user->can('kpi.view'), $label);
            $this->assertSame($rows, KpiEntry::query()->visibleTo($user)->count(), $label);
            $this->assertSame($all, Gate::forUser($user)->allows('viewAll', KpiMonth::class), $label);
            $this->assertSame($all, Gate::forUser($user)->allows('close', KpiMonth::class), $label);
            $this->assertSame($label === 'admin', Gate::forUser($user)->allows('manage', KpiPlan::class), $label);

            $report = $scoring->reportFor($user, '2026-12');
            $this->assertSame($all, $report['company'] !== null, $label);

            if (! $all) {
                $this->assertEmpty(array_diff(array_column($report['people'], 'user_id'), [$user->id]), "{$label} reads someone else's figures");
                $this->assertSame(0, KpiEntry::query()->visibleTo($user)->whereNull('user_id')->count(), "{$label} reads the unassigned rows");
                $this->assertSame(0, KpiPlan::query()->visibleTo($user)->whereNull('user_id')->count(), "{$label} reads the company plan");
                $this->assertSame(0, KpiPlanChange::query()->visibleTo($user)->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', '!=', $user->id))->count(), $label);
            }

            foreach (KpiEntry::all() as $entry) {
                $this->assertSame($all || $entry->user_id === $user->id, Gate::forUser($user)->allows('view', $entry), $label);
                $this->assertFalse(Gate::forUser($user)->allows('update', $entry), $label);
                $this->assertFalse(Gate::forUser($user)->allows('delete', $entry), $label);
            }

            $this->assertFalse(Gate::forUser($user)->allows('create', KpiEntry::class), "{$label}: no manual entries");
        }

        $this->assertSame(1, KpiPlanChange::query()->visibleTo($this->salesManager)->count());

        foreach ([User::factory()->create()->assignRole('customer'), User::factory()->create()] as $outsider) {
            $this->assertFalse($outsider->can('kpi.view'));
            $this->assertSame(0, KpiEntry::query()->visibleTo($outsider)->count());
            $this->assertSame(0, KpiPlan::query()->visibleTo($outsider)->count());
            $this->assertSame(0, KpiPlanChange::query()->visibleTo($outsider)->count());
            $this->assertSame([], $scoring->reportFor($outsider, '2026-12')['people']);
            $this->assertFalse(Gate::forUser($outsider)->allows('viewAny', KpiEntry::class));
        }
    }

    public function test_only_admin_writes_plans_and_a_started_month_needs_a_reason_for_copy_too(): void
    {
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-11', 30_000_000, 'Oʻtgan oy');

        foreach ([$this->finance, $this->salesManager, $this->operator, $this->courier, $this->technician, $this->purchaser] as $actor) {
            foreach ([
                fn () => $plans->set($actor, $actor, KpiCode::SalesRevenue, '2027-01', 1_000_000),
                fn () => $plans->copyFromPrevious($actor, '2027-01'),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail("{$actor->name} wrote a plan.");
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        try {
            $plans->copyFromPrevious($this->admin, '2026-12');
            $this->fail('A started month was filled without a reason.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('kpi.errors.plan_reason_required'), $exception->getMessage());
        }

        $this->assertSame(1, $plans->copyFromPrevious($this->admin, '2026-12', 'Oʻtgan oydan'));
        $this->assertSame(0, $plans->copyFromPrevious($this->admin, '2026-12', 'Oʻtgan oydan'), 'Nothing left to copy.');
        $change = KpiPlanChange::query()->latest('id')->first();
        $this->assertTrue($change->after_start);
        $this->assertSame($this->admin->id, $change->changed_by);
        $this->assertNull($change->old_target);
        $this->assertEquals(30_000_000, (float) $change->new_target);
    }

    public function test_months_close_only_in_order_never_twice_and_a_closed_month_takes_no_row_from_the_service_or_the_database(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', config('app.timezone')));
        $invoice = $this->issued();
        $payment = $this->pay($invoice);
        $this->assertSame('2026-11', $this->ledger()->sole()->period);

        $closer = app(KpiMonthClose::class);
        $this->assertNotNull($closer->refusal('2026-11', $this->finance), 'The month has not ended.');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', config('app.timezone')));
        $this->assertNotNull($closer->refusal('2026-12', $this->finance), 'The current month.');
        $this->assertNotNull($closer->refusal('2026-10', $this->finance), 'Before the start month.');

        $closer->close('2026-11', $this->finance);
        $this->assertNotNull($closer->refusal('2026-11', $this->finance));
        $this->assertFalse(method_exists($closer, 'reopen'), 'No reopen path.');
        $frozen = KpiMonth::query()->where('period', '2026-11')->sole()->snapshot;

        // The minus and the re-payment (bank date in closed November) go to December; November's figures don't move.
        $this->removeAllocations($payment);
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-28 10:00', config('app.timezone')));
        $this->assertSame(['2026-11', '2026-12', '2026-12'], $this->ledger()->pluck('period')->all());
        $this->assertSame(KpiPeriodReason::MonthClosed, $this->ledger()->last()->reason);
        $this->assertEquals(6_900_000, (float) KpiEntry::query()->where('period', '2026-11')->sum('amount'));
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-11')->sole()->snapshot);
        $this->assertSame($frozen, app(KpiScoring::class)->report('2026-11'));

        try {
            DB::table('kpi_entries')->insert(['kpi_source_id' => KpiSource::query()->value('id'), 'kpi_code' => 'sales_revenue', 'source_type' => 'order',
                'source_id' => $invoice->order_id, 'seq' => 99, 'streak' => 9, 'amount' => 1, 'amount_net' => 1, 'kind' => 'fully_paid', 'period' => '2026-11',
                'reason' => 'bank_date', 'cause' => 'order_paid', 'event_at' => now()]);
            $this->fail('The database took a row into a closed month.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('KPI month is closed', $exception->getMessage());
        }
    }

    public function test_export_of_a_closed_month_two_csv_files_with_bom_crlf_quoting_and_a_log_and_no_opening_rows(): void
    {
        // An opening row (paid in October, before the start) and a November row.
        KpiPeriods::setStartMonth('2026-11');
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', config('app.timezone')));
        $this->paidOrder();
        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', config('app.timezone')));
        $this->salesManager->update(['name' => 'Oʻgʻiloy "Aziza", Каримова']);
        $this->paidOrder();
        $this->assertSame([KpiEntryKind::Opening, KpiEntryKind::FullyPaid], $this->ledger()->pluck('kind')->all());
        $this->assertNull($this->ledger()->first()->period);

        $export = app(KpiExport::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', config('app.timezone')));

        try {
            $export->files('2026-11', $this->finance);
            $this->fail('An open month was exported.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(0, KpiExportLog::count());
        }

        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $company = KpiMonth::query()->where('period', '2026-11')->sole()->snapshot['company'];
        $this->assertEquals(6_900_000, $company['fact'], 'The opening row is in no total.');

        // The name changes after the close: the export still prints what was frozen.
        $this->salesManager->update(['name' => 'Renamed Later']);
        $files = $export->files('2026-11', $this->finance);

        foreach ($files as $name => $csv) {
            $this->assertStringStartsWith("\u{FEFF}", $csv, $name);
            $this->assertTrue(mb_check_encoding($csv, 'UTF-8'), $name);
            $this->assertSame(substr_count($csv, "\n"), substr_count($csv, "\r\n"), "{$name}: every line ends in CRLF");
            $this->assertStringContainsString('"Oʻgʻiloy ""Aziza"", Каримова"', $csv, $name);
            $this->assertStringNotContainsString('Renamed Later', $csv, $name);
        }

        $ledger = $export->ledger('2026-11', $this->finance);
        $this->assertCount(2, $ledger, 'Header + the November row; the opening row is not exported.');
        $this->assertSame(['summary', 'ledger'], KpiExportLog::query()->orderBy('id')->pluck('file')->all());
        $this->assertSame([$this->finance->id], KpiExportLog::query()->pluck('user_id')->unique()->all());
        $this->assertSame(['2026-11'], KpiExportLog::query()->pluck('period')->unique()->all());

        foreach ([$this->salesManager, $this->operator, $this->technician, $this->purchaser, $this->courier] as $viewer) {
            try {
                $export->files('2026-11', $viewer);
                $this->fail("{$viewer->name} exported the month.");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(2, KpiExportLog::count());
    }

    public function test_a_rolled_back_business_transaction_leaves_no_dirty_mark_and_no_row(): void
    {
        $invoice = $this->issued();
        $payment = $this->confirmedPayment(6_900_000);

        try {
            DB::transaction(function () use ($payment, $invoice): void {
                app(PaymentAllocations::class)->allocate($payment, $this->finance, [$invoice->id => 6_900_000]);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(ClientInvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame(0, KpiSource::query()->whereNotNull('dirty_at')->count());
        $this->assertCount(0, $this->ledger());
    }

    public function test_retest_scoring_boundaries_exact_70_and_150_through_the_real_figures(): void
    {
        $this->assertSame(70.0, KpiScoring::score(KpiScoring::achievement(4_830_000, 6_900_000)));
        $this->assertSame(70.0, KpiScoring::score(KpiScoring::achievement(7, 10)));
        $this->assertSame(0.0, KpiScoring::score(KpiScoring::achievement(6_999_999, 10_000_000)));
        $this->assertSame(150.0, KpiScoring::score(KpiScoring::achievement(15, 10)));
        $this->assertSame(150.0, KpiScoring::score(KpiScoring::achievement(15_000_001, 10_000_000)));
        $this->assertGreaterThan(150.0, KpiScoring::achievement(15_000_001, 10_000_000), 'The real achievement is kept.');

        $this->paidOrder();
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');
        $kpi = fn (): array => collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->salesManager->id);

        // 6 900 000 of 4 600 000 = exactly 150 %; one soʻm less plan → capped; 6 900 000 of 9 857 143 = 69,99999 % → 0.
        foreach ([[4_600_000, 150.0], [4_599_999, 150.0], [9_857_142, null], [9_857_143, 0.0], [9_857_144, 0.0]] as [$plan, $score]) {
            $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', $plan, 'Reja');
            $s1 = $kpi()['kpis']['sales_revenue'];
            $this->assertEqualsWithDelta(6_900_000 * 100 / $plan, $s1['achievement'], 1e-9);

            if ($score === null) {
                $this->assertGreaterThanOrEqual(70.0, $s1['score']);
                $this->assertEqualsWithDelta(70.0, $s1['score'], 0.0001);
            } else {
                $this->assertSame($score, $s1['score'], 'plan {$plan}');
            }
        }

        // 0 × 84,6 % + 100 × 15,4 %.
        $this->assertEqualsWithDelta(10 * 100 / 65, $kpi()['total'], 1e-9);
        $this->assertEqualsWithDelta(84.6, $kpi()['kpis']['sales_revenue']['weight'], 0.05);
        $this->assertEqualsWithDelta(15.4, $kpi()['kpis']['new_paying_clients']['weight'], 0.05);
    }

    public function test_retest_a_fact_only_kpi_beside_scored_ones_never_blocks_or_joins_the_total(): void
    {
        // A sales manager who is also a technician: S1 + S3 scored, service revenue fact-only with no plan.
        $this->salesManager->assignRole('technical-service');
        $this->paidOrder();
        $plans = app(KpiPlans::class);
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_900_000, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-12', 1, 'Reja');

        $person = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->salesManager->id);
        $this->assertSame(['sales_revenue', 'new_paying_clients', 'service_revenue'], array_keys($person['kpis']));
        $this->assertNull($person['kpis']['service_revenue']['plan']);
        $this->assertNull($person['kpis']['service_revenue']['score']);
        $this->assertNull($person['kpis']['service_revenue']['weight']);
        $this->assertSame('plain', $person['kpis']['service_revenue']['mode']);
        $this->assertSame(100.0, $person['total'], 'The unplanned fact-only KPI neither voids nor enters the total.');

        // With a service plan the fact-only KPI still has no score and the total does not move.
        $plans->set($this->admin, $this->salesManager, KpiCode::ServiceRevenue, '2026-12', 1_000_000, 'Reja');
        $person = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->salesManager->id);
        $this->assertSame(0.0, $person['kpis']['service_revenue']['achievement']);
        $this->assertNull($person['kpis']['service_revenue']['score']);
        $this->assertSame(100.0, $person['total']);
    }

    public function test_retest_plan_targets_counts_1_to_999_money_above_zero(): void
    {
        $plans = app(KpiPlans::class);
        $refused = function (KpiCode $code, mixed $target) use ($plans): void {
            try {
                $plans->set($this->admin, $this->salesManager, $code, '2027-01', $target);
                $this->fail('Accepted '.json_encode($target).' for {$code->value}');
            } catch (TransitionNotAllowed) {
                $this->assertSame(0, KpiPlan::query()->where('kpi_code', $code)->count());
            }
        };

        foreach ([0, '0', '00', 1000, '1 000', -1, '1,5', 'abc', 2.5] as $bad) {
            $refused(KpiCode::NewPayingClients, $bad);
        }

        foreach ([0, '0', -5, '12.5', '1e6', 'x'] as $bad) {
            $refused(KpiCode::SalesRevenue, $bad);
        }

        $this->assertEquals(999, (float) $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-01', '999')->target);
        $this->assertEquals(1, (float) $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2027-01', 1)->target);
        $this->assertEquals(1, (float) $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', 1)->target);
        $this->assertEquals(1_500_000_000, (float) $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', '1 500 000 000')->target);
        $this->assertNull($plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', ''), 'Empty = no plan.');
        $this->assertSame(1, KpiPlan::count());
    }

    public function test_retest_database_guards_references_only_to_null_everything_else_frozen(): void
    {
        $this->paidOrder();
        $id = DB::table('kpi_entries')->value('id');
        $row = fn (): object => DB::table('kpi_entries')->where('id', $id)->first();
        $refused = function (array $change) use ($id): void {
            try {
                DB::table('kpi_entries')->where('id', $id)->update($change);
                $this->fail('The database accepted '.json_encode($change));
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        };

        foreach ([
            ['user_id' => $this->otherManager->id], ['company_id' => $this->perOrderClient->id], ['caused_by' => $this->admin->id],
            ['service_ticket_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], ['amount' => 1], ['amount_net' => 1], ['period' => '2027-01'],
            ['user_name' => 'X'], ['kind' => 'opening'], ['cause_text' => 'x'], ['payment_number' => 'x'], ['self_caused' => 1],
            ['trigger' => 'backfill'], ['new_client' => 0], ['bank_date' => '2020-01-01'], ['streak' => 5], ['seq' => 7],
        ] as $change) {
            $refused($change);
        }

        // A deleted record nulls its reference; once null it can not be pointed anywhere again.
        DB::table('kpi_entries')->where('id', $id)->update(['user_id' => null, 'company_id' => null, 'caused_by' => null]);
        $this->assertNull($row()->user_id);
        $this->assertNull($row()->company_id);
        $this->assertSame('Aziza Karimova', $row()->user_name, 'The name text stays.');
        $refused(['user_id' => $this->salesManager->id]);
        $refused(['company_id' => $this->annualClient->id]);
        $this->assertEquals(6_900_000, (float) $row()->amount);
    }

    public function test_retest_backfill_rerun_after_go_live_must_not_turn_a_live_payment_into_an_opening_row(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->travelTo(CarbonImmutable::parse('2026-11-25 10:00', config('app.timezone')));
        $invoice = $this->issued();

        // Live, after go-live: the payment is allocated on 2 December (bank date 30 November); its job is still queued.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', config('app.timezone')));
        Queue::fake();
        $this->pay($invoice, bankAt: CarbonImmutable::parse('2026-11-30 15:00', config('app.timezone')));
        $this->assertCount(0, $this->ledger());

        // Someone repeats the go-live command ('safe to repeat') before the job runs.
        $this->artisan('kpi:reconcile', ['--all' => true])->assertSuccessful();

        $entry = $this->ledger()->sole();
        $this->assertSame(KpiEntryKind::FullyPaid, $entry->kind, 'A live event after go-live is never an opening row (coordinator item 6).');
        $this->assertSame('2026-12', $entry->period);
    }

    public function test_retest_backfill_in_mixed_states_old_paid_orders_open_live_ones_count_and_a_rerun_changes_nothing(): void
    {
        // Before go-live, no evaluation ran: A paid in October with its hook mark still set, B paid in October with no
        // mark at all (as before the KPI code existed).
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00', config('app.timezone')));
        $a = $this->issued();
        $this->pay($a);
        $b = $this->issued();
        $this->pay($b);
        KpiSource::query()->where('source_id', $b->order_id)->delete();
        $c = $this->issued();

        // After go-live: C is paid live on 2 December with a November bank date, D fully in December;
        // both jobs are still queued when the backfill runs.
        // Go-live on 1 December: the backfill opens A and B and clears C's October mark (not paid: no row).
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', config('app.timezone')));
        $this->artisan('kpi:reconcile', ['--all' => true, '--start' => '2026-12'])->assertSuccessful();
        $this->assertSame([KpiEntryKind::Opening, KpiEntryKind::Opening], $this->ledger()->pluck('kind')->all());
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', config('app.timezone')));
        $this->pay($c, bankAt: CarbonImmutable::parse('2026-11-30 15:00', config('app.timezone')));
        $d = $this->issued();
        $this->pay($d);
        $this->assertCount(2, $this->ledger(), 'The two live jobs are still queued.');

        $this->artisan('kpi:reconcile', ['--all' => true])->assertSuccessful();

        $rows = $this->ledger()->keyBy('source_id');
        $this->assertCount(4, $rows);
        $this->assertSame([KpiEntryKind::Opening, null], [$rows[$a->order_id]->kind, $rows[$a->order_id]->period]);
        $this->assertSame([KpiEntryKind::Opening, null], [$rows[$b->order_id]->kind, $rows[$b->order_id]->period]);
        $this->assertSame([KpiEntryKind::FullyPaid, '2026-12', KpiPeriodReason::BeforeStart], [$rows[$c->order_id]->kind, $rows[$c->order_id]->period, $rows[$c->order_id]->reason]);
        $this->assertSame([KpiEntryKind::FullyPaid, '2026-12', KpiPeriodReason::BankDate], [$rows[$d->order_id]->kind, $rows[$d->order_id]->period, $rows[$d->order_id]->reason]);
        $this->assertEquals(13_800_000, app(KpiScoring::class)->compute('2026-12')['company']['fact'], 'Opening rows count nowhere.');

        $this->artisan('kpi:reconcile', ['--all' => true])->assertSuccessful();
        $this->artisan('kpi:reconcile')->assertSuccessful();
        $this->assertCount(4, $this->ledger());
        $this->assertSame(0, KpiSource::query()->whereNotNull('dirty_at')->count());
    }

    public function test_retest_export_numbers_whole_money_and_one_decimal_comma_percentages(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', config('app.timezone')));
        $this->paidOrder();
        $plans = app(KpiPlans::class);
        // 6 900 000 of 6 523 077 = 105,7785… %; one new client of 3 = 33,33 % → score 0.
        $plans->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-11', 6_523_077, 'Reja');
        $plans->set($this->admin, $this->salesManager, KpiCode::NewPayingClients, '2026-11', 3, 'Reja');
        $plans->set($this->admin, null, KpiCode::CompanyRevenue, '2026-11', 9_000_000, 'Reja');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', config('app.timezone')));
        app(KpiMonthClose::class)->close('2026-11', $this->finance);

        $export = app(KpiExport::class);
        $row = collect($export->summary('2026-11', $this->finance))->first(fn (array $row): bool => $row[1] === 'Aziza Karimova');
        $this->assertSame(['6900000', '6523077', '105,8', '105,8', '1', '3', '33,3', '0,0'], array_map('strval', array_slice($row, 3, 8)));
        $this->assertSame('89,5', (string) $row[15], '55 / 65 × 105,78 + 0.');
        $company = collect($export->summary('2026-11', $this->finance))->last();
        $this->assertSame(['6900000', '9000000', '76,7'], array_map('strval', array_slice($company, 16, 3)));

        $csv = $export->files('2026-11', $this->finance);
        $this->assertStringContainsString(';6900000;6523077;105,8;105,8;1;3;33,3;0,0;', $csv['summary']);
        $this->assertDoesNotMatchRegularExpression('/\d\.\d/', $csv['summary'], 'No decimal point anywhere.');
        $ledger = $export->ledger('2026-11', $this->finance)[1];
        $this->assertSame(['6900000', '6160714'], [(string) $ledger[5], (string) $ledger[6]]);
        // The snapshot keeps the exact values; only the export rounds.
        $frozen = collect(KpiMonth::query()->where('period', '2026-11')->sole()->snapshot['people'])->firstWhere('user_id', $this->salesManager->id);
        $this->assertEqualsWithDelta(6_900_000 * 100 / 6_523_077, $frozen['kpis']['sales_revenue']['achievement'], 1e-9);
    }

    /**
     * DEFECT (spec .claude/crm/kpi.html §3 + §12 Q1, pm decided 2026-12-02): a scored KPI with no plan → no score and
     * NO TOTAL ("—" with the reason). KpiScoring::total() drops the unplanned KPI and scales the rest to 100 % instead.
     */
    public function test_defect_a_missing_plan_on_one_scored_kpi_must_leave_the_total_empty(): void
    {
        $this->paidOrder();
        app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2026-12', 6_000_000, 'Reja');

        $person = collect(app(KpiScoring::class)->compute('2026-12')['people'])->firstWhere('user_id', $this->salesManager->id);

        $this->assertNull($person['kpis']['new_paying_clients']['plan']);
        $this->assertNull($person['kpis']['new_paying_clients']['score']);
        $this->assertNull($person['total'], 'New paying clients has no plan: the total is not calculated (Q1).');
    }

    /**
     * DEFECT (U8 "zero below 70 % of plan"; spec §3 "Rounding is display only… the stored values decide"): the
     * threshold and the cap are applied to the achievement already rounded to one decimal, so 69,96 % scores 70.
     */
    public function test_defect_the_70_percent_threshold_must_use_the_unrounded_achievement(): void
    {
        $this->assertSame(0.0, KpiScoring::score(KpiScoring::achievement(6_996, 10_000)), '69,96 % is below 70 %.');
    }

    /**
     * DEFECT (pm note 1 / spec K16: technical service = fact / plan / achievement only; "Team table and export leave the
     * score cells empty"): the data layer and the export give a technician a score.
     */
    public function test_defect_a_technician_has_no_score_in_the_figures_or_the_export(): void
    {
        KpiPeriods::setStartMonth('2026-11');
        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', config('app.timezone')));
        $this->pay($this->ticketInvoice());
        app(KpiPlans::class)->set($this->admin, $this->technician, KpiCode::ServiceRevenue, '2026-11', 1_000_000, 'Reja');

        $kpi = collect(app(KpiScoring::class)->compute('2026-11')['people'])->firstWhere('user_id', $this->technician->id)['kpis']['service_revenue'];
        $this->assertNotNull($kpi['achievement']);
        $this->assertNull($kpi['score'], 'No score for technical service until Part C2.');

        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', config('app.timezone')));
        app(KpiMonthClose::class)->close('2026-11', $this->finance);
        $row = collect(app(KpiExport::class)->summary('2026-11', $this->finance))->first(fn (array $row): bool => $row[1] === $this->technician->name);
        // Columns: month, person, role, then fact / plan / achievement / score per code (sales, new clients, service).
        $this->assertNull($row[14], 'The service revenue score cell stays empty.');
        $this->assertSame(__('kpi.export.status_no_total'), $row[19]);
    }

    /**
     * DEFECT (spec K15: "Empty = no plan; 0 refused"): a plan of 0 is saved; it then shows a plan with no achievement.
     */
    public function test_defect_a_plan_of_zero_is_refused(): void
    {
        try {
            app(KpiPlans::class)->set($this->admin, $this->salesManager, KpiCode::SalesRevenue, '2027-01', 0);
        } catch (TransitionNotAllowed) {
        }

        $this->assertSame(0, KpiPlan::count(), 'A zero plan was stored.');
    }

    /**
     * DEFECT (review §5.1 "No update, no delete"): the database lets a raw UPDATE move a ledger row to another user
     * (user_id is outside the trigger's frozen columns so the FK can null it; a change to another user is not blocked).
     */
    public function test_defect_the_database_refuses_moving_a_ledger_row_to_another_user(): void
    {
        $this->paidOrder();

        try {
            DB::table('kpi_entries')->update(['user_id' => $this->otherManager->id]);
        } catch (QueryException) {
        }

        $this->assertSame($this->salesManager->id, (int) DB::table('kpi_entries')->value('user_id'));
    }
}
