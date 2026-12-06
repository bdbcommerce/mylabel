<?php

namespace Tests\Feature\Kpi;

use App\Enums\KpiMeasure;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RegistrationStatus;
use App\Models\CompanyRegistration;
use App\Models\KpiMonth;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Kpi\KpiExport;
use App\Services\Kpi\KpiMeasures;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiScoring;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Feature\PurchaseOrders\GoodsReceiptFixtures;
use Tests\Feature\PurchaseOrders\PurchaseOrderFixtures;
use Tests\TestCase;
use Throwable;

/**
 * QA probes for S15a-2 part 4 (purchase manager P1–P5b, admin A1 / A3, information only), through the real purchase
 * order and goods receipt workflows rather than hand-written history rows.
 */
class KpiMeasuresPart4QaTest extends TestCase
{
    use GoodsReceiptFixtures, PurchaseOrderFixtures, RefreshDatabase;

    private User $secondAdmin;

    private User $otherPurchaser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPurchaseOrders();
        $this->secondAdmin = User::factory()->create(['name' => 'Ikkinchi Admin'])->assignRole('admin');
        $this->otherPurchaser = User::factory()->create(['name' => 'Boshqa Taʼminot'])->assignRole('purchase-manager');
        $this->at('2026-12-01 09:00');
    }

    private function at(string $moment): CarbonImmutable
    {
        $time = CarbonImmutable::parse($moment, config('app.timezone'));
        $this->travelTo($time);

        return $time;
    }

    /**
     * @return array<string, mixed>
     */
    private function person(User $user, string $period = '2026-12'): array
    {
        return collect(app(KpiScoring::class)->compute($period)['people'])->firstWhere('user_id', $user->id) ?? [];
    }

    public function test_the_snapshot_through_the_real_workflow_and_p2_p3_on_a_real_receipt(): void
    {
        // Auto-approved PO (10 000 000 = the threshold): 3 printers + 100 label rolls, expected 10 December.
        $draft = $this->draft([[$this->printer, 3, 3_000_000], [$this->labels, 100, 10_000]]);
        $this->workflow()->update($draft, $this->purchaser, ['expected_at' => '2026-12-10']);
        $po = $this->workflow()->submit($draft->fresh(), $this->purchaser)->load('items');
        $this->assertSame(PurchaseOrderStatus::Approved, $po->status);
        $this->assertSame('2026-12-10', $po->fresh()->expected_at_approval->toDateString());

        // A later edit of the expected date through the workflow (if it is allowed at all) never moves the snapshot.
        try {
            $this->workflow()->update($po->fresh(), $this->purchaser, ['expected_at' => '2026-12-25']);
        } catch (Throwable) {
        }

        $this->assertSame('2026-12-10', $po->fresh()->expected_at_approval->toDateString());

        // Receipt on 9 December: 2 of 3 printers, all labels; the admin returns it once, then approves.
        $this->at('2026-12-09 10:00');
        $receipt = $this->receipts()->submit($this->counted($po->fresh()->load('items')), $this->purchaser);
        $receipt = $this->receipts()->returnToDraft($receipt->fresh(), $this->admin, 'Seriya raqamini tekshiring');
        $receipt = $this->receipts()->submit($receipt->fresh(), $this->purchaser);
        $this->receipts()->approve($receipt->fresh(), $this->secondAdmin);
        $this->at('2026-12-11 10:00');
        $dayAfter = $this->person($this->purchaser)['measures']['supplier_on_time']['count'];
        $this->at('2026-12-12 10:00');
        $twoDaysAfter = $this->person($this->purchaser)['measures']['supplier_on_time']['count'];
        $this->assertSame([2, 2], [$dayAfter, $twoDaysAfter], 'DEFECT: a PO due on 10 December is counted from the 11th (the date has passed), not only from the 12th.');

        $row = $this->person($this->purchaser)['measures'];
        $this->assertSame([2, 1], [$row['supplier_on_time']['count'], $row['supplier_on_time']['hits']], 'Printers 2 of 3 by the date: a miss; labels: a hit.');
        $this->assertSame([1, 0], [$row['receipt_first_pass']['count'], $row['receipt_first_pass']['hits']], 'Returned once before approval.');
        $this->assertSame(0, $this->person($this->otherPurchaser)['measures']['supplier_on_time']['count']);

        // Developer choice (documented): closing the remaining printer keeps that line a miss.
        $this->workflow()->closeRemaining($po->fresh(), $this->purchaser, 'Taʼminotchida qolmadi');
        $after = $this->person($this->purchaser)['measures']['supplier_on_time'];
        $this->assertSame([2, 1], [$after['count'], $after['hits']]);

        // A1 saw the same receipt as two requests of one team queue: returned, then approved.
        $a1 = $this->person($this->admin)['measures']['approval_turnaround'];
        $this->assertSame(2, $a1['count']);
        $this->assertSame($a1['items'], $this->person($this->secondAdmin)['measures']['approval_turnaround']['items'], 'Both admins carry the same figure.');
        $this->assertSame($a1['fact'], $this->person($this->secondAdmin)['measures']['approval_turnaround']['fact']);
    }

    public function test_a1_cycles_own_document_routing_open_requests_and_the_sole_admin(): void
    {
        // 09:00 submitted, 10:00 returned, 11:00 submitted again, 12:00 approved: two decisions in time.
        $po = $this->workflow()->submit($this->largeDraft(), $this->purchaser);
        $this->at('2026-12-01 10:00');
        $po = $this->workflow()->returnToDraft($po->fresh(), $this->admin, 'Narxni tekshiring');
        $this->at('2026-12-01 11:00');
        $po = $this->workflow()->submit($po->fresh(), $this->purchaser);
        $this->at('2026-12-01 12:00');
        $this->workflow()->approve($po->fresh(), $this->secondAdmin);

        // An admin's own PO goes to the other admin (never self-approved with two admins).
        $own = $this->workflow()->submit($this->largeDraft($this->admin), $this->admin);
        $this->at('2026-12-01 13:00');

        try {
            $this->workflow()->approve($own->fresh(), $this->admin);
            $this->fail('An admin approved their own PO with another admin present.');
        } catch (Throwable $exception) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $exception);
        }

        $this->workflow()->approve($own->fresh(), $this->secondAdmin);

        // Decision of 2026-12-06: a request open past its limit counts as a miss with its age so far.
        $open = $this->workflow()->submit($this->largeDraft(), $this->purchaser);
        $this->at('2026-12-03 10:00');

        $a1 = $this->person($this->admin)['measures']['approval_turnaround'];
        $this->assertSame([4, 3], [$a1['count'], $a1['hits']]);
        $this->assertSame([], $a1['excluded']);
        $this->assertContains((string) $open->id, array_column($a1['items'], 'id'));
        $this->assertNull($a1['weight']);
        $this->assertTrue($a1['info_only']);

        // The sole admin deciding their own request: left out and counted apart.
        $this->secondAdmin->syncRoles([]);
        $solo = $this->workflow()->submit($this->largeDraft($this->admin), $this->admin);
        $this->at('2026-12-03 11:00');
        $solo = $this->workflow()->approve($solo->fresh(), $this->admin);
        $this->assertTrue((bool) $solo->fresh()->self_approved);
        $a1 = $this->person($this->admin)['measures']['approval_turnaround'];
        $this->assertSame(4, $a1['count']);
        $this->assertSame(['self_decided' => 1], $a1['excluded']);
    }

    public function test_nobody_else_reads_the_rows_and_the_items_follow_the_viewer(): void
    {
        $this->at('2026-11-10 10:00');
        $this->approved();
        $this->at('2026-12-07 09:00');
        $po = $this->workflow()->submit($this->draft([[$this->printer, 2, 4_400_000]]), $this->purchaser);
        $registration = CompanyRegistration::factory()->create(['status' => RegistrationStatus::Approved, 'company_name' => 'Yangi Mijoz QA MChJ',
            'created_at' => now(), 'reviewed_at' => now()->addHour()]);
        $this->at('2026-12-07 12:00');
        $measures = app(KpiMeasures::class);

        foreach ([$this->otherPurchaser, $this->salesManager, $this->operator, $this->technician, $this->courier] as $viewer) {
            foreach ([$this->purchaser, $this->admin] as $subject) {
                try {
                    $measures->forPerson($viewer, '2026-12', $subject->id);
                    $this->fail("{$viewer->name} read {$subject->name}'s measures.");
                } catch (AuthorizationException) {
                }

                $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $subject->id]))->assertForbidden();
                $this->actingAs($viewer)->get(route('crm.kpi.person', ['user' => $subject->id, 'measure' => 'purchase_price_change']))->assertForbidden();
            }

            $this->actingAs($viewer)->get(route('crm.kpi.team'))->assertForbidden();
            $own = $this->actingAs($viewer)->followingRedirects()->get(route('crm.kpi', ['measure' => 'purchase_price_change']))->assertOk()->getContent();
            $this->assertStringNotContainsString($po->number, $own, $viewer->name);
            $this->assertStringNotContainsString('Yangi Mijoz QA', $this->actingAs($viewer)->followingRedirects()->get(route('crm.kpi', ['measure' => 'registration_decisions']))->getContent());
        }

        // The purchase manager: own list with the price difference and a PO link; no total, weight or "scored from".
        $html = $this->actingAs($this->purchaser)->get(route('crm.kpi', ['measure' => 'purchase_price_change']))->assertOk()->getContent();
        $this->assertStringContainsString(route('crm.purchase-orders.show', $po), $html);
        $this->assertStringContainsString('714286', preg_replace('/[^0-9A-Za-z<>]+/', '', strip_tags($html)), '2 × (4 400 000 − 4 000 000) incl. VAT = 714 286 net of VAT.');
    }

    public function test_the_admin_is_never_scored_the_purchase_manager_from_march_and_registration_names_need_registrations_view(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->at('2027-06-08 09:00');
        $this->workflow()->submit($this->largeDraft(), $this->purchaser);
        $this->at('2027-06-08 10:00');
        $po = PurchaseOrder::query()->sole();
        $this->workflow()->approve($po, $this->admin);
        CompanyRegistration::factory()->create(['status' => RegistrationStatus::Approved, 'company_name' => 'Yangi Mijoz QA MChJ', 'created_at' => now(), 'reviewed_at' => now()->addHour()]);
        $this->at('2027-06-09 10:00');

        // Admin (U7): information only in every month, no total, weight or scored-from.
        $row = $this->person($this->admin, '2027-06');
        $this->assertNull($row['total']);

        foreach ($row['measures'] as $code => $measure) {
            $this->assertSame([true, false, null, null], [$measure['info_only'], $measure['counts'], $measure['weight'], $measure['scored_from']], $code);
        }

        $html = $this->actingAs($this->admin)->get(route('crm.kpi', ['month' => '2027-06']))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-kpi-total-value', $html);
        $this->assertStringNotContainsString('data-kpi-later', $html);

        // Purchase manager (decision 2026-12-06): information only through 2027-02, scored from 2027-03 with the
        // weights 25 / 15 / 20 / 15 / 15 / 10; June has only P4 with no earlier price, so nothing counts → no total.
        foreach (['2026-12', '2027-02'] as $period) {
            $info = $this->person($this->purchaser, $period);
            $this->assertNull($info['total'], $period);
            $this->assertSame(['2027-03'], array_values(array_unique(array_column($info['measures'], 'scored_from'))), $period);
            $this->assertSame([true], array_values(array_unique(array_column($info['measures'], 'info_only'))), $period);
            $this->assertSame([null], array_values(array_unique(array_column($info['measures'], 'weight'))), $period);
        }

        $this->assertSame(['backorder_cover' => 25, 'supplier_on_time' => 15, 'receipt_first_pass' => 20, 'purchase_price_change' => 15, 'supplier_invoice_review' => 15, 'supplier_invoice_first_pass' => 10], config('crm.kpi.weights.purchase-manager'));
        $this->assertContains('purchase-manager', config('crm.kpi.score_roles'));
        $this->assertNotContains('admin', config('crm.kpi.score_roles'));
        $june = $this->person($this->purchaser, '2027-06');
        $this->assertSame([false], array_values(array_unique(array_column($june['measures'], 'info_only'))));

        // A second PO of the same product 2 % dearer: P4 = +2 % → score 60 (100 at 0 %, 0 at +5 %), the only measure
        // with items, so the total is 60 and P4 carries the whole weight.
        $dearer = $this->workflow()->submit($this->draft([[$this->printer, 3, 5_100_000]]), $this->purchaser);
        $this->workflow()->approve($dearer->fresh(), $this->admin);
        $this->at('2027-06-09 11:00');
        $june = $this->person($this->purchaser, '2027-06');
        $this->assertEqualsWithDelta(2.0, $june['measures']['purchase_price_change']['fact'], 0.001);
        $this->assertEqualsWithDelta(60.0, $june['measures']['purchase_price_change']['score'], 0.001);
        $this->assertEqualsWithDelta(60.0, $june['total'], 0.001);
        $this->assertEqualsWithDelta(100.0, $june['measures']['purchase_price_change']['weight'], 0.001);
        $this->actingAs($this->purchaser)->get(route('crm.kpi', ['month' => '2027-06']))->assertOk()->assertSee('data-kpi-total-value', false)->assertDontSee('data-kpi-later', false);
        $team = $this->actingAs($this->finance)->get(route('crm.kpi.team', ['month' => '2027-06']))->assertOk()->getContent();
        $this->assertStringContainsString('data-team-total="'.$this->purchaser->id.'"', $team, 'The purchase group shows the total on Team.');
        $this->assertStringNotContainsString('data-team-total="'.$this->admin->id.'"', $team, 'Never for an admin.');

        // A third PO far above the last price: P4 passes +5 % → score 0 and the card says "at the zero-score point".
        $far = $this->workflow()->submit($this->draft([[$this->printer, 3, 6_000_000]]), $this->purchaser);
        $this->workflow()->approve($far->fresh(), $this->admin);
        $this->at('2027-06-09 11:30');
        $this->assertSame(0.0, (float) $this->person($this->purchaser, '2027-06')['measures']['purchase_price_change']['score']);
        $this->actingAs($this->purchaser)->get(route('crm.kpi', ['month' => '2027-06']))->assertOk()->assertSee(__('kpi_ui.flags.at_zero'))->assertDontSee(__('kpi_ui.flags.twice'));

        $this->assertSame(3, $this->person($this->admin, '2027-06')['measures'][KpiMeasure::ApprovalTurnaround->value]['count']);

        // A3: the admin gets the name and a link to the registration; finance (no registrations.view) neither.
        $admin = $this->actingAs($this->admin)->get(route('crm.kpi', ['month' => '2027-06', 'measure' => 'registration_decisions']))->assertOk()->getContent();
        $this->assertStringContainsString('Yangi Mijoz QA MChJ', $admin);
        $this->assertStringContainsString('registration=', $admin);
        $finance = $this->actingAs($this->finance)->get(route('crm.kpi.person', ['user' => $this->admin->id, 'month' => '2027-06', 'measure' => 'registration_decisions']))->assertOk()->getContent();
        $this->assertFalse($this->finance->can('registrations.view'));
        $this->assertStringNotContainsString('Yangi Mijoz QA', $finance);
        $this->assertStringNotContainsString('registration=', $finance);
    }

    /**
     * Decision of 2026-12-06: a request still open at a month end and already past its limit is a miss in that month
     * with its age so far, counted once; its later decision only adds to a control figure.
     */
    public function test_a1_counts_a_long_open_request_once_across_three_months(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->at('2026-12-28 09:00');
        $po = $this->workflow()->submit($this->largeDraft(), $this->purchaser);
        $a1 = fn (string $period): array => $this->person($this->admin, $period)['measures']['approval_turnaround'];

        // Same day, one hour later: inside the limit, not an item yet.
        $this->at('2026-12-28 10:00');
        $this->assertSame(0, $a1('2026-12')['count']);

        // Seen in January: open past its limit at the December month end → a December miss.
        $this->at('2027-01-04 10:00');
        $december = $a1('2026-12');
        $this->assertSame([1, 0], [$december['count'], $december['hits']]);
        $this->assertSame((string) $po->id, $december['items'][0]['id']);
        app(KpiMonthClose::class)->close('2026-12', $this->finance);
        $frozen = KpiMonth::query()->where('period', '2026-12')->sole()->snapshot;

        // Still open through January: not counted a second time.
        $this->at('2027-02-02 10:00');
        $this->assertSame(0, $a1('2027-01')['count']);
        app(KpiMonthClose::class)->close('2027-01', $this->finance);

        // Decided in February: no new item, only the control figure.
        $this->at('2027-02-03 10:00');
        $this->workflow()->approve($po->fresh(), $this->admin);
        $this->at('2027-02-03 11:00');
        $february = $a1('2027-02');
        $this->assertSame(0, $february['count']);
        $this->assertSame(1, $february['control']['decided_late_counted_earlier']);
        $this->assertSame($frozen, KpiMonth::query()->where('period', '2026-12')->sole()->snapshot);
        $this->assertSame(1, collect(app(KpiScoring::class)->report('2026-12')['people'])->firstWhere('user_id', $this->admin->id)['measures']['approval_turnaround']['count']);
    }

    /**
     * Retest 2: the registrant's name follows the viewer at read time, also in a closed month whose snapshot was
     * taken by an admin; the export Status wording per role in an information month.
     */
    public function test_a_closed_month_keeps_registration_names_from_finance_and_the_export_status_per_role(): void
    {
        KpiPeriods::setStartMonth('2026-12');
        $this->at('2026-12-07 09:00');
        $named = CompanyRegistration::factory()->create(['status' => RegistrationStatus::Approved, 'company_name' => 'Yangi Mijoz QA MChJ', 'created_at' => now(), 'reviewed_at' => now()->addHour()]);
        $this->workflow()->approve($this->workflow()->submit($this->largeDraft(), $this->purchaser)->fresh(), $this->admin);
        $this->at('2027-01-04 10:00');
        app(KpiMonthClose::class)->close('2026-12', $this->admin);
        $measures = app(KpiMeasures::class);

        foreach (['live code path on the snapshot' => '2026-12'] as $period) {
            $asAdmin = collect($measures->forPerson($this->admin, $period, $this->admin->id))->firstWhere('code', 'registration_decisions')['items'][0];
            $asFinance = collect($measures->forPerson($this->finance, $period, $this->admin->id))->firstWhere('code', 'registration_decisions')['items'][0];
            $this->assertSame('Yangi Mijoz QA MChJ', $asAdmin['number']);
            $this->assertStringContainsString('registration='.$named->id, (string) $asAdmin['url']);
            $this->assertNull($asFinance['url']);
            $this->assertStringNotContainsString('Yangi Mijoz', json_encode($asFinance, JSON_UNESCAPED_UNICODE));
            $this->assertSame(__('kpi.registration_label', ['id' => $named->id]), $asFinance['number']);
        }

        $page = $this->actingAs($this->finance)->get(route('crm.kpi.person', ['user' => $this->admin->id, 'month' => '2026-12', 'measure' => 'registration_decisions']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Yangi Mijoz', $page);
        $this->assertStringNotContainsString('registration=', $page);
        $this->assertStringContainsString('Yangi Mijoz QA MChJ', $this->actingAs($this->admin)->get(route('crm.kpi', ['month' => '2026-12', 'measure' => 'registration_decisions']))->assertOk()->getContent());

        // Export Status in an information month: the purchase manager "no total", the admin "information only".
        $summary = app(KpiExport::class)->summary('2026-12', $this->finance);
        $status = array_search(__('kpi.export.status'), $summary[0], true);
        $rows = collect($summary)->keyBy(fn (array $row): string => (string) $row[1]);
        $this->assertSame(__('kpi.export.status_no_total'), $rows[$this->purchaser->name][$status]);
        $this->assertSame(__('kpi.export.status_info_only'), $rows[$this->admin->name][$status]);
    }
}
