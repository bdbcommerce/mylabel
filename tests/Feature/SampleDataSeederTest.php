<?php

namespace Tests\Feature;

use App\Enums\ClientInvoiceStatus;
use App\Enums\DeliveryStatus;
use App\Enums\EDocumentStatus;
use App\Enums\GoodsReceiptRejectReason;
use App\Enums\LeadKind;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentDirection;
use App\Enums\PriceAgreementStatus;
use App\Enums\PriceSource;
use App\Enums\ProductKind;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Enums\ReservationStatus;
use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ClientInvoice;
use App\Models\ClientInvoiceItem;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DeliveryItemSerial;
use App\Models\DocumentSequence;
use App\Models\DocumentStatusHistory;
use App\Models\EDocument;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\GoodsReceiptItem;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\KpiPlan;
use App\Models\KpiPlanChange;
use App\Models\KpiSource;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PriceAgreement;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductCompatibility;
use App\Models\ProductPrice;
use App\Models\PurchaseOrder;
use App\Models\Refund;
use App\Models\ServiceTicket;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\SupplierInvoice;
use App\Models\Task;
use App\Models\TelegramMessage;
use App\Models\Tender;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\InvoiceBilling;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiReconciler;
use App\Services\Kpi\KpiScoring;
use App\Services\Payments\CreditPosition;
use App\Services\Pricing\SaasCalculator;
use App\Services\ServiceTickets\ServiceSettings;
use App\Services\Shop\ProductSpecs;
use Database\Seeders\DevStaffSeeder;
use Database\Seeders\EDocumentSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SampleDataSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RolePermissionSeeder::class, DevStaffSeeder::class]);
        User::factory()->create()->assignRole('admin');
        $this->seed(SampleDataSeeder::class);
    }

    /**
     * S15a QA nits: every demo ticket that reached ready has completed_at, and its → ready / → closed history rows are
     * exactly completed_at / closed_at (never earlier).
     */
    public function test_demo_service_tickets_have_completion_times_matching_their_history(): void
    {
        $tickets = ServiceTicket::query()->whereIn('status', [ServiceTicketStatus::Ready, ServiceTicketStatus::Closed])->get();
        $this->assertNotEmpty($tickets);

        foreach ($tickets as $ticket) {
            $this->assertNotNull($ticket->completed_at, $ticket->number);
            $ready = $ticket->statusHistory()->where('to_status', ServiceTicketStatus::Ready->value)->latest('id')->first();
            $this->assertTrue($ready->created_at->equalTo($ticket->completed_at), $ticket->number.' → ready');

            if ($ticket->status === ServiceTicketStatus::Closed) {
                $closed = $ticket->statusHistory()->where('to_status', ServiceTicketStatus::Closed->value)->latest('id')->first();
                $this->assertTrue($closed->created_at->equalTo($ticket->closed_at), $ticket->number.' → closed');
            }
        }
    }

    /**
     * S15a: the demo KPI data comes from the real evaluator (backfill), with plans and last month closed; a second run
     * of the seeder (skipped) and of the backfill change nothing.
     */
    public function test_the_kpi_demo_data_is_built_by_the_evaluator_and_last_month_is_closed(): void
    {
        $previous = KpiPeriods::previous(KpiPeriods::current());
        $entries = KpiEntry::count();

        $this->assertGreaterThan(0, $entries);
        // QA 2026-12-02: demo plans are entered before their months start, so none shows as changed after the start.
        $this->assertSame(0, KpiPlanChange::query()->where('after_start', true)->count());
        $this->assertGreaterThan(0, KpiPlan::count());
        $this->assertSame($previous, KpiPeriods::startMonth());
        $this->assertTrue(KpiMonth::query()->where('period', $previous)->sole()->isClosed());
        $this->assertEquals(KpiSource::query()->sum('counted_amount'), KpiEntry::query()->sum('amount'), 'The ledger sums to what is counted.');
        $this->assertTrue(KpiPlan::query()->whereNull('user_id')->where('kpi_code', 'company_revenue')->exists());

        // Demo content for the part 2 screens (this month, all through the real workflows).
        $current = KpiPeriods::current();
        $this->assertTrue(KpiEntry::where('period', $current)->where('kind', 'reversal')->exists(), 'No minus row.');
        $this->assertTrue(KpiEntry::where('period', $current)->where('kind', 'repaid')->exists(), 'No repaid row.');
        $this->assertTrue(KpiEntry::where('period', $current)->whereNull('user_id')->exists(), 'No unassigned row.');
        $this->assertTrue(KpiEntry::where('period', $current)->where('kpi_code', 'service_revenue')->whereNotNull('user_id')->exists(), 'No technician row.');
        $this->assertTrue(KpiEntry::where('period', $current)->where('new_client', true)->exists(), 'No new paying client.');
        $people = collect(app(KpiScoring::class)->compute($current)['people'])->filter(fn (array $person): bool => in_array('sales-manager', $person['roles'], true));
        $achievements = $people->map(fn (array $person): ?float => $person['kpis']['sales_revenue']['achievement'])->filter(fn (?float $value): bool => $value !== null && $value > 0);
        $this->assertTrue($achievements->contains(fn (float $value): bool => $value > 100), 'Nobody above plan.');
        $this->assertTrue($achievements->contains(fn (float $value): bool => $value < 70), 'Nobody below 70 %.');

        // S15a-2: the measures have something to show, and the closed month's snapshot (items included) stays small.
        $measures = $people->flatMap(fn (array $person): array => array_values($person['measures']));
        $this->assertTrue($measures->contains(fn (array $measure): bool => $measure['code'] === 'price_discipline' && $measure['hits'] > 0), 'No line below list.');
        $this->assertTrue($measures->contains(fn (array $measure): bool => $measure['code'] === 'offer_win_rate' && $measure['count'] > 0), 'No offer in the win rate.');
        $this->assertTrue($measures->contains(fn (array $measure): bool => $measure['code'] === 'overdue_share' && $measure['count'] > 0), 'No open invoice.');
        $this->assertLessThan(1_000_000, strlen((string) json_encode(KpiMonth::query()->where('period', $previous)->value('snapshot'))));

        // S15a-2 part 2: every operator / finance / courier measure has a figure for someone this month or last.
        $all = collect([$current, $previous])->flatMap(fn (string $period): array => app(KpiScoring::class)->report($period)['people'])
            ->flatMap(fn (array $person): array => array_values($person['measures'] ?? []));
        $empty = collect(['order_processing', 'dispatch_time', 'delivery_accuracy', 'website_requests', 'invoicing_speed', 'payment_backlog', 'company_overdue', 'refund_turnaround', 'month_close', 'supplier_invoice_approval', 'on_time_delivery', 'paperwork', 'damage_rate'])
            ->reject(fn (string $code): bool => $all->contains(fn (array $measure): bool => $measure['code'] === $code && $measure['fact'] !== null))->values()->all();
        $this->assertSame([], $empty, 'Measures without demo data.');

        $this->seed(SampleDataSeeder::class);
        app(KpiReconciler::class)->all();
        $this->assertSame($entries, KpiEntry::count());
    }

    /**
     * QA 2026-11-29: a second db:seed adds no e-documents and no history rows.
     */
    public function test_the_e_document_seeder_runs_once(): void
    {
        $this->seed(EDocumentSeeder::class);
        $counts = [EDocument::count(), DocumentStatusHistory::count()];

        $this->seed(EDocumentSeeder::class);

        $this->assertSame($counts, [EDocument::count(), DocumentStatusHistory::count()]);
    }

    public function test_the_e_document_demo_data_links_to_seeded_deliveries(): void
    {
        $this->seed(EDocumentSeeder::class);

        $this->assertEqualsCanonicalizing(EDocumentStatus::cases(), EDocument::pluck('status')->unique()->values()->all());
        $this->assertGreaterThan(0, EDocument::query()->where('linkable_type', 'delivery')->where('is_current', true)->count());
        $this->assertGreaterThan(0, EDocument::query()->unmatched()->count());
        $this->assertGreaterThan(0, EDocument::query()->trackingStopped()->count());
    }

    public function test_it_covers_every_offer_order_and_delivery_status(): void
    {
        $this->assertEqualsCanonicalizing(OfferStatus::cases(), Offer::pluck('status')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(OrderStatus::cases(), Order::pluck('status')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(DeliveryStatus::cases(), Delivery::pluck('status')->unique()->values()->all());
        $this->assertEqualsCanonicalizing(ServiceTicketType::cases(), ServiceTicket::pluck('type')->unique()->values()->all());
    }

    /**
     * S15a-2 part 3: the seeded technician has a figure on every technician measure (T2 on its base month two back).
     */
    public function test_the_demo_technician_has_a_figure_on_every_technician_measure(): void
    {
        $technician = User::where('email', 'technical-service@example.com')->sole();
        $period = KpiPeriods::of(now()->subDay());
        $person = collect(app(KpiScoring::class)->report($period)['people'])->firstWhere('user_id', $technician->id);

        foreach (['repair_turnaround', 'billing_overrides', 'pre_sale_turnaround', 'on_site_on_time'] as $code) {
            $this->assertGreaterThan(0, $person['measures'][$code]['count'], $code);
            $this->assertNotNull($person['measures'][$code]['fact'], $code);
        }

        $current = collect(app(KpiScoring::class)->report(KpiPeriods::of(now()))['people'])->firstWhere('user_id', $technician->id)['measures']['first_time_fix'];
        $this->assertSame(3, $current['count']);
        $this->assertSame(2, $current['hits'], 'One unit came back within 30 days.');
    }

    /**
     * S15a-2 part 4: the seeded purchase manager and the admins have a figure on every new measure, in the current or
     * the previous month (the procurement demo runs about three weeks back).
     */
    public function test_the_demo_purchase_manager_and_admin_have_a_figure_on_every_new_measure(): void
    {
        $months = [KpiPeriods::of(now()), KpiPeriods::previous(KpiPeriods::of(now()))];
        $people = collect($months)->flatMap(fn (string $period): array => app(KpiScoring::class)->report($period)['people']);
        $buyer = User::where('email', 'purchase-manager@example.com')->sole();
        $admin = User::role('admin')->orderBy('id')->first();
        $count = fn (User $user, string $code): int => (int) $people->where('user_id', $user->id)->sum(fn (array $person): int => (int) ($person['measures'][$code]['count'] ?? 0));

        foreach (['backorder_cover', 'supplier_on_time', 'receipt_first_pass', 'purchase_price_change', 'supplier_invoice_review', 'supplier_invoice_first_pass'] as $code) {
            $this->assertGreaterThan(0, $count($buyer, $code), $code);
        }

        foreach (['approval_turnaround', 'registration_decisions'] as $code) {
            $this->assertGreaterThan(0, $count($admin, $code), $code);
        }

        $buyerRow = $people->firstWhere('user_id', $buyer->id);
        if (collect($buyerRow['measures'])->contains(fn (array $measure): bool => $measure['info_only'])) {
            $this->assertNull($buyerRow['total'], 'No total while the purchase manager measures are information only.');
        }
        $this->assertNull($people->firstWhere('user_id', $admin->id)['total'], 'Admins are information only (U7).');
        $this->assertSame(0, PurchaseOrder::query()->whereNotNull('approved_at')->whereNull('expected_at_approval')->count(), 'Every approved demo PO has its snapshot.');
    }

    /**
     * S16: a few demo products carry the crm/item columns and a 1C main supplier (one not matched yet).
     */
    public function test_demo_products_carry_the_new_1c_columns(): void
    {
        $this->assertSame(3, Product::whereNotNull('class_code')->count());
        $this->assertSame('04811001013000000', Product::whereNotNull('class_code')->orderBy('id')->first()->class_code);
        $this->assertSame(3, Product::whereNotNull('main_supplier_external_id')->count());
        $this->assertGreaterThanOrEqual(1, Product::whereNull('main_supplier_id')->whereNotNull('main_supplier_external_id')->count());
    }

    public function test_it_covers_s14_service_states_for_the_demo(): void
    {
        $this->assertEqualsCanonicalizing(ServiceTicketStatus::cases(), ServiceTicket::pluck('status')->unique()->values()->all());
        $this->assertTrue(ServiceTicket::query()->unreviewedOverride()->exists(), 'No billing override.');
        $this->assertTrue(Equipment::whereNotNull('serial_conflict_kind')->exists(), 'No serial conflict.');
        $this->assertTrue(ServiceTicket::whereNotNull('source_goods_receipt_id')->exists(), 'No pre-sale test from a receipt.');
        $this->assertTrue(ServiceTicket::where('status', ServiceTicketStatus::AwaitingParts)->whereHas('items', fn ($query) => $query->whereNotNull('short_since'))->exists(), 'The awaiting_parts ticket has no short line (QA m2).');
        $this->assertSame(0, DB::table('equipment')->whereNotNull('warranty_until')->pluck('warranty_until')->reject(fn ($date): bool => preg_match('/^\d{4}-\d{2}-\d{2}( 00:00:00)?$/', (string) $date) === 1)->count(), 'warranty_until is a date (no time of day).');
        $this->assertSame(0, Equipment::where('origin', 'delivery')->orWhere(fn ($query) => $query->where('status', 'sold')->whereNotNull('delivery_item_id'))
            ->get()->reject(fn (Equipment $unit): bool => DeliveryItemSerial::where('delivery_item_id', $unit->delivery_item_id)->where('serial_normalized', $unit->serial_normalized)->exists())->count(),
            'Every unit sold on a delivery has the matching delivery serial row.');
    }

    public function test_it_covers_s11_billing_payments_and_refunds(): void
    {
        $billing = app(InvoiceBilling::class);

        $this->assertEqualsCanonicalizing(ClientInvoiceStatus::cases(), ClientInvoice::pluck('status')->unique()->values()->all());
        $this->assertTrue(ClientInvoice::query()->overdue()->exists(), 'No overdue invoice.');
        $this->assertTrue(ClientInvoice::whereNotNull('delivery_id')->whereNull('number')->exists(), 'No draft without a number.');
        $this->assertSame(['delivery', 'service_only', 'service_ticket'], $billing->queue()->pluck('kind')->unique()->sort()->values()->all(), 'Unbilled deliveries, a service-only order and a closed paid service ticket (S14) wait in the queue.');
        $this->assertTrue(Delivery::whereHas('clientInvoices', fn ($query) => $query->where('status', '!=', 'cancelled'))->exists(), 'No billed delivery.');

        foreach (ClientInvoice::whereIn('status', ['partially_paid', 'paid'])->whereNotNull('order_id')->get() as $invoice) {
            $this->assertEquals((float) $invoice->allocations()->active()->sum('amount'), (float) $invoice->paid_total, $invoice->number);
        }

        $this->assertTrue(Payment::where('unallocated_amount', '>', 0)->whereNotNull('company_id')->where('status', 'confirmed')->exists(), 'No unallocated credit.');
        $this->assertTrue(Payment::whereNull('company_id')->whereNotNull('payer_tax_id')->where('review_flag', 'unknown_company')->exists(), 'No unknown payer (D6).');
        $this->assertEqualsCanonicalizing(RefundStatus::cases(), Refund::pluck('status')->unique()->values()->all());
        $this->assertNotNull(Refund::where('status', 'paid')->value('payment_id'));
        $this->assertSame(0, Refund::whereNull('bank_account_snapshot')->count());

        // Part B demo: auto and manual allocations, a part payment, a 1C-cancelled payment with its removed allocation.
        $this->assertEqualsCanonicalizing(['auto', 'manual'], PaymentAllocation::query()->distinct()->pluck('source')->map(fn ($source) => $source->value)->all());
        $this->assertTrue(ClientInvoice::where('status', 'partially_paid')->exists());
        $cancelled = Payment::where('review_flag', 'cancelled_1c')->sole();
        $this->assertSame('cancelled', $cancelled->status->value);
        $this->assertSame(1, $cancelled->allocations()->whereNotNull('removed_at')->count());

        // S14 (QA m3): one service-ticket invoice (no order, issued with our bank snapshot); due dates are plain dates.
        $ticketInvoice = ClientInvoice::whereNull('order_id')->sole();
        $this->assertNotNull($ticketInvoice->service_ticket_id);
        $this->assertNotNull($ticketInvoice->bank_details);
        foreach (ClientInvoice::query()->toBase()->whereNotNull('due_date')->pluck('due_date') as $dueDate) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $dueDate);
        }
    }

    public function test_it_covers_the_s11_credit_block_states(): void
    {
        $byTaxId = fn (string $taxId): Company => Company::where('tax_id', $taxId)->sole();
        $newOrder = fn (Company $company): Order => Order::where('company_id', $company->id)->where('status', OrderStatus::New)->latest('created_at')->firstOrFail();

        $under = CreditPosition::check($byTaxId('305123456'));
        $this->assertNotNull($under['limit']);
        $this->assertFalse($under['blocked'], 'Toshkent Ofis Servis should be under its limit.');

        $overLimit = CreditPosition::check($byTaxId('311789012'), $newOrder($byTaxId('311789012')));
        $this->assertTrue($overLimit['over_limit'], 'Hamkor Sugʻurta should be over its limit.');

        $mirobod = $byTaxId('308456789');
        $overdueOnly = CreditPosition::check($mirobod);
        $this->assertNull($overdueOnly['limit']);
        $this->assertTrue($overdueOnly['blocked'] && $overdueOnly['overdue']->isNotEmpty());
        $this->assertSame(1, Order::query()->creditApprovalAsked()->where('company_id', $mirobod->id)->count());

        $this->assertTrue(Order::query()->acceptedOverCredit()->exists());
    }

    public function test_seeded_telegram_bot_messages_are_plain_text_like_real_sends(): void
    {
        $this->assertTrue(TelegramMessage::where('sent_by_bot', true)->exists());
        $this->assertFalse(TelegramMessage::where('text', 'like', '%<b>%')->orWhere('text', 'like', '%</%')->orWhere('text', 'like', '%&amp;%')->exists());
    }

    public function test_it_seeds_demo_volume(): void
    {
        // CRM/1C clients only: Mini App registrations add buyer companies that stay pending/rejected until reviewed.
        $this->assertSame(25, Company::where('is_client', true)->where('registration_status', RegistrationStatus::Approved)->count());
        $this->assertTrue(Company::where('is_client', true)->where('registration_status', RegistrationStatus::Pending)->exists(), 'No pending Mini App buyer registration.');
        $this->assertGreaterThanOrEqual(3, Company::where('is_supplier', true)->count());
        $this->assertGreaterThanOrEqual(55, Product::count());
        $this->assertGreaterThanOrEqual(38, Offer::count());
        $this->assertGreaterThanOrEqual(48, Order::count());
        $this->assertGreaterThanOrEqual(10, Lead::count());
        // S5 shop form leads: one per kind, unassigned; the repair request is matched to a known client.
        $formLeads = Lead::whereNotNull('kind')->get();
        $this->assertEqualsCanonicalizing(['offer_request', 'custom_label', 'repair', 'callback'], $formLeads->map(fn (Lead $lead) => $lead->kind->value)->all());
        $this->assertTrue($formLeads->every(fn (Lead $lead) => $lead->manager_id === null && $lead->detailRows() !== []));
        $this->assertNotNull($formLeads->firstWhere('kind', LeadKind::Repair)->matched_company_id);
        $this->assertGreaterThanOrEqual(6, Tender::count());
        $this->assertGreaterThanOrEqual(12, Task::count());
        $this->assertGreaterThanOrEqual(3, PriceAgreement::where('status', PriceAgreementStatus::Active)->count());
        $this->assertSame(1, PriceAgreement::where('status', PriceAgreementStatus::Expired)->count());
        $this->assertTrue(StockBalance::where('on_hand', 0)->exists(), 'No out-of-stock product.');
        $this->assertSame(Warehouse::where('code', 'TSH-01')->value('id'), Setting::where('key', 'stock.default_warehouse_id')->sole()->value);
    }

    public function test_client_ownership_is_spread_and_document_managers_follow_the_visibility_rule(): void
    {
        $salesManagers = User::role('sales-manager')->get();

        $this->assertGreaterThanOrEqual(3, $salesManagers->count());
        $salesManagers->each(fn (User $manager) => $this->assertGreaterThan(0, $manager->managedCompanies()->count(), "{$manager->email} owns no clients."));
        $this->assertGreaterThanOrEqual(3, Company::where('is_client', true)->whereNull('manager_id')->count());

        foreach ([Offer::with('company')->get(), Order::with('company')->get()] as $documents) {
            $documents->each(fn (Offer|Order $document) => $this->assertSame(
                $document instanceof Order && $document->offer_id !== null ? Offer::find($document->offer_id)->manager_id : ($document->company->manager_id ?? $document->created_by),
                $document->manager_id,
                "{$document->number}: manager must be the client's manager, else the creator (orders from offers copy the offer).",
            ));
        }

        $salesManagerIds = $salesManagers->pluck('id');
        foreach ([Offer::class, Order::class] as $class) {
            $this->assertTrue(
                $class::whereIn('manager_id', $salesManagerIds)->whereIn('created_by', $salesManagerIds)->whereColumn('manager_id', '!=', 'created_by')->exists(),
                "No {$class} created by a sales manager other than the client's manager.",
            );
            $this->assertTrue(
                $class::whereHas('company', fn ($query) => $query->whereNull('manager_id'))->exists(),
                "No {$class} for an unassigned client.",
            );
        }
    }

    public function test_every_price_source_used_by_the_precedence_rules_appears(): void
    {
        $sources = OrderItem::distinct()->pluck('price_source')
            ->merge(OfferItem::distinct()->pluck('price_source'))
            ->unique()->values()->all();

        foreach ([PriceSource::Manual, PriceSource::Agreement, PriceSource::PriceType] as $source) {
            $this->assertContains($source, $sources);
        }

        $this->assertEqualsCanonicalizing(['client', 'integrator', 'dealer'], PriceType::pluck('code')->all());
        // A pending Mini App registration has no price type yet; every approved client has one.
        $this->assertSame(0, Company::where('is_client', true)->where('registration_status', RegistrationStatus::Approved)->whereNull('price_type_id')->count());
        $this->assertSame(Product::count() * 3, ProductPrice::count());
    }

    public function test_document_totals_are_vat_inclusive_whole_sum_and_match_their_lines(): void
    {
        $documents = collect([Offer::class, Order::class, ClientInvoice::class, PurchaseOrder::class, SupplierInvoice::class, ServiceTicket::class])
            ->flatMap(fn (string $class) => $class::with('items')->get());

        $this->assertNotEmpty($documents);

        foreach ($documents as $document) {
            $label = class_basename($document).' '.$document->number;
            $billable = $document->items->filter(fn ($item): bool => $item->is_billable ?? true);

            foreach ($document->items as $item) {
                // S11: an invoice goods line copies its signed delivery line's amounts (F12: the last shipment of a line
                // takes the remainder), so it can differ from qty × price by rounding.
                $expected = $item instanceof ClientInvoiceItem && $item->delivery_item_id !== null
                    ? ['line_total' => (float) $item->deliveryItem->line_total, 'vat_amount' => (float) $item->deliveryItem->vat_amount]
                    : DocumentTotals::line($item->qty, $item->unit_price, $item->discount_pct ?? 0, $item->vat_rate);
                $this->assertEquals($expected['line_total'], (float) $item->line_total, "{$label} line {$item->line_no} line_total");
                $this->assertEquals($expected['vat_amount'], (float) $item->vat_amount, "{$label} line {$item->line_no} vat_amount");
                $this->assertEquals(0, fmod((float) $item->unit_price, 1), "{$label} line {$item->line_no} unit price is not whole sum");
            }

            $this->assertEquals($billable->sum(fn ($item): float => (float) $item->line_total), (float) $document->total, "{$label} total");
            $this->assertEquals($billable->sum(fn ($item): float => (float) $item->vat_amount), (float) $document->vat_total, "{$label} vat_total");
            $this->assertEquals((float) $document->total - (float) $document->vat_total, (float) $document->subtotal, "{$label} subtotal");
        }

        $orderFromOffer = Order::whereNotNull('offer_id')->with('offer')->first();
        $this->assertEquals((float) $orderFromOffer->offer->total, (float) $orderFromOffer->total);
    }

    public function test_status_history_is_a_complete_chain_ending_in_the_current_status(): void
    {
        foreach ([Offer::class, Order::class] as $class) {
            foreach ($class::with('statusHistory')->get() as $document) {
                $history = $document->statusHistory->sortBy([['created_at', 'asc'], ['id', 'asc']])->values();

                $this->assertNotEmpty($history, "{$document->number} has no history.");
                $this->assertNull($history->first()->from_status, "{$document->number} history must start with creation.");
                $this->assertSame($document->status->value, $history->last()->to_status, "{$document->number} last history step is not its status.");
                $this->assertTrue($history->first()->created_at->equalTo($document->created_at), "{$document->number} created_at is not its first history step.");

                $history->skip(1)->each(fn ($step, int $index) => $this->assertSame($history[$index - 1]->to_status, $step->from_status, "{$document->number} history chain is broken."));
                $history->each(fn ($step) => $this->assertTrue($step->created_at->between(now()->subDays(95), now()), "{$document->number} history date out of range."));
            }
        }

        Offer::where('status', OfferStatus::Expired)->with('statusHistory')->get()->each(function (Offer $offer): void {
            $expiry = $offer->statusHistory->firstWhere('to_status', OfferStatus::Expired->value);
            $this->assertNull($expiry->user_id, 'Offers expire through the system job.');
            $this->assertTrue($expiry->created_at->gt($offer->valid_until));
        });

        Order::where('status', OrderStatus::Cancelled)->with('statusHistory')->get()->each(fn (Order $order) => $this->assertNotEmpty(
            $order->statusHistory->firstWhere('to_status', OrderStatus::Cancelled->value)->comment,
            "{$order->number} cancelled without a reason.",
        ));
    }

    public function test_offers_turn_into_at_most_one_order_and_every_accepted_offer_has_one(): void
    {
        $this->assertSame(0, Order::whereNotNull('offer_id')->groupBy('offer_id')->havingRaw('count(*) > 1')->count('offer_id'));
        $this->assertTrue(Order::whereNull('offer_id')->exists(), 'No direct order.');

        foreach (Offer::all() as $offer) {
            $orders = Order::where('offer_id', $offer->id)->get();
            $this->assertCount($offer->status === OfferStatus::Accepted ? 1 : 0, $orders, "{$offer->number} ({$offer->status->value})");

            if ($orders->isNotEmpty()) {
                $order = $orders->first();
                $this->assertSame($offer->created_by, $order->created_by);
                $this->assertSame($offer->manager_id, $order->manager_id);
                $this->assertTrue($order->items->every(fn (OrderItem $item): bool => $item->offer_item_id !== null), "{$order->number} lines are not linked to the offer lines.");
            }
        }
    }

    public function test_reservations_and_backorders_match_the_order_status(): void
    {
        $this->assertTrue(OrderItem::where('is_backorder', true)->exists(), 'No backorder line.');

        foreach (Order::with('items.product', 'items.reservations')->get() as $order) {
            foreach ($order->items as $item) {
                $reservations = $item->reservations;
                $isService = $item->product?->kind === ProductKind::Service;

                if ($order->status === OrderStatus::New || $isService) {
                    $this->assertCount(0, $reservations, "{$order->number} line {$item->line_no} must not be reserved.");
                    $this->assertFalse($item->is_backorder, "{$order->number} line {$item->line_no} can't be a backorder before acceptance.");

                    continue;
                }

                $active = $reservations->where('status', ReservationStatus::Active)->sum('qty');
                match ($order->status) {
                    OrderStatus::Accepted => $this->assertEquals((float) $item->qty, $reservations->where('status', '!=', ReservationStatus::Released)->sum('qty'), "{$order->number} line {$item->line_no} is not reserved in full."),
                    OrderStatus::Delivered => $this->assertEquals([0.0, (float) $item->qty], [(float) $active, (float) $reservations->where('status', ReservationStatus::Consumed)->sum('qty')], "{$order->number} line {$item->line_no} must be fully consumed."),
                    OrderStatus::Cancelled => $this->assertEquals(0, $active, "{$order->number} line {$item->line_no} still holds a reservation."),
                    default => null,
                };
            }
        }
    }

    public function test_offer_and_order_numbers_follow_document_dates(): void
    {
        foreach (['offer' => Offer::class, 'order' => Order::class] as $type => $class) {
            $numbers = $class::orderBy('created_at')->orderBy('id')->pluck('number')->all();
            $sorted = $numbers;
            sort($sorted);

            $this->assertSame($sorted, $numbers, "{$type} numbers are not in date order.");
            $this->assertSame(count($numbers), (int) DocumentSequence::where('document_type', $type)->sum('last_number'));
            $this->assertMatchesRegularExpression('/^'.DocumentSequence::PREFIXES[$type].'-\d{4}-\d{6}$/', $numbers[0]);
        }
    }

    public function test_contacts_hold_participant_roles_and_attach_to_companies(): void
    {
        $contacts = User::role(['customer', 'supplier'])->get();

        $this->assertNotEmpty($contacts);
        $contacts->each(fn (User $contact) => $this->assertNotEmpty($contact->companies, "{$contact->email} has no company."));
        $contacts->each(fn (User $contact) => $this->assertSame(
            1,
            $contact->companies->where('pivot.is_primary', true)->count(),
            "{$contact->email} must have exactly one primary company.",
        ));
        $this->assertTrue(User::role('customer')->whereHas('companies', null, '>', 1)->exists(), 'No contact shared by two companies.');
        $this->assertTrue(Company::where('is_client', true)->where('is_supplier', true)->exists());
    }

    public function test_purchase_orders_are_in_sums_only_including_the_import_one(): void
    {
        // S12 D1 (user, 2026-11-16): UZS only; the import from Dubai is a sums PO with its invoice and payment in sums.
        $this->assertSame(['UZS'], PurchaseOrder::distinct()->pluck('currency')->all());
        $this->assertSame(0, PurchaseOrder::whereNotNull('exchange_rate')->orWhereNotNull('exchange_rate_date')->count());

        $importOrder = PurchaseOrder::whereHas('company', fn ($query) => $query->where('is_foreign', true))->sole();
        $invoice = SupplierInvoice::where('purchase_order_id', $importOrder->id)->sole();
        $payment = $invoice->payments()->sole();

        $this->assertSame('ru', $importOrder->language);
        $this->assertSame('UZS', $invoice->currency);
        $this->assertSame('UZS', $payment->currency);
        $this->assertSame(PaymentDirection::Outgoing, $payment->direction);
        $this->assertSame(0.0, (float) $importOrder->vat_total);
        $this->assertNotEmpty($importOrder->goodsReceipts);
        $this->assertSame(['UZS'], Order::distinct()->pluck('currency')->all());
    }

    public function test_goods_receipts_show_waiting_approved_with_expenses_and_serialized_units(): void
    {
        $waiting = GoodsReceipt::query()->waitingForApproval()->get();
        $this->assertCount(1, $waiting);
        $this->assertSame(GoodsReceiptRejectReason::NotOrdered, $waiting->sole()->items->firstWhere('qty_rejected', '>', 0)->reject_reason_code);

        // Addendum §7: every split method, and one cancelled receipt whose expense is kept as cancelled.
        $this->assertSame(['manual', 'qty', 'value', 'weight'], GoodsReceiptExpense::query()->distinct()->pluck('allocation_method')->map->value->sort()->values()->all());
        $cancelled = GoodsReceipt::where('status', 'cancelled')->sole();
        $this->assertNotNull($cancelled->expenses()->sole()->cancelled_at);
        $this->assertTrue($cancelled->needsManualOneCCancel());
        $this->assertSame(0, GoodsReceiptExpense::query()->whereNull('cancelled_at')->whereHas('goodsReceipt', fn ($query) => $query->where('status', 'cancelled'))->count());

        $import = GoodsReceipt::whereHas('purchaseOrder.company', fn ($query) => $query->where('is_foreign', true))->sole();
        $this->assertTrue($import->isPosted());
        $this->assertNotSame($import->approved_by, $import->created_by, 'Counted and approved by different people.');
        $this->assertSame(['qty', 'value'], $import->expenses->pluck('allocation_method')->map->value->sort()->values()->all());
        $import->expenses->each(fn ($expense) => $this->assertSame(
            (int) round($expense->netAmount()),
            (int) round((float) $expense->allocations->sum('net_amount')),
            'Allocations add up to the net expense.',
        ));
        $this->assertSame(24, $import->items->firstWhere('serials', '!=', null)->supplier_warranty_months);

        // C7: supplier warranty from the receipt line, not the product's client warranty.
        $unit = Equipment::where('serial_number', 'LVX4Z00871')->sole();
        $this->assertSame($import->received_at->copy()->addMonths(24)->toDateString(), $unit->supplier_warranty_until->toDateString());
        $this->assertSame('lvx4z00871', $unit->serial_normalized);
        $this->assertSame(0, GoodsReceiptItem::whereNull('purchase_order_item_id')->count());
    }

    public function test_purchase_orders_carry_the_workflow_fields_and_history(): void
    {
        $approved = PurchaseOrder::whereNotNull('approved_at')->get();

        $this->assertNotEmpty($approved);
        $approved->each(function (PurchaseOrder $purchaseOrder): void {
            $this->assertNotNull($purchaseOrder->submitted_by, "{$purchaseOrder->number} has no submitter.");
            $this->assertNotSame($purchaseOrder->approved_by, $purchaseOrder->created_by, "{$purchaseOrder->number} was approved by its creator.");
            $this->assertTrue($purchaseOrder->statusHistory()->whereIn('event', ['approved', 'auto_approved'])->exists(), "{$purchaseOrder->number} has no approval history.");
        });

        $this->assertTrue(PurchaseOrder::where('status', 'cancelled')->whereNotNull('cancelled_at')->whereNull('external_1c_id')->exists());
        $this->assertTrue(PurchaseOrder::where('status', 'sent')->whereNotNull('sent_at')->where('sync_state', 'synced')->whereNotNull('external_1c_id')->exists());
        $this->assertTrue(PurchaseOrder::where('status', 'pending_approval')->whereNull('approved_at')->whereNull('external_1c_id')->exists());
    }

    public function test_catalog_has_prices_stock_compatibility_and_serials(): void
    {
        $printhead = Product::where('sku', 'ML-PH-ZD421-203')->sole();
        $printer = Product::where('sku', 'ZD4A042-30EM00EZ')->sole();

        $this->assertTrue($printhead->compatibleModels->contains($printer));
        $this->assertContains('Zebra ZD420t', $printhead->compatibilities->pluck('model_name')->all());
        $this->assertGreaterThanOrEqual(3_500_000, (float) $printer->base_price);
        $this->assertSame('CN', $printer->country_of_origin);
        $this->assertGreaterThan(0, StockBalance::count());
        // 5 received units plus the serial-conflict example (S14).
        $this->assertSame(6, Equipment::where('product_id', $printer->id)->count());
        $this->assertTrue(Payment::has('allocations', '>', 1)->exists(), 'No payment covering several invoices.');
    }

    public function test_receipt_rolls_have_one_paper_width_and_drawing_categories_are_on(): void
    {
        foreach (['ML-RP-5830' => '57', 'ML-RP-8080' => '80'] as $sku => $width) {
            $roll = Product::where('sku', $sku)->with(['category.parent', 'receiptRollSpec', 'specValues'])->sole();
            $rows = app(ProductSpecs::class)->rows($roll);
            $widthRows = array_values(array_filter($rows, fn (array $row): bool => in_array($row['key'], ['paper_width', 'receipt_paper_width'], true)));

            $this->assertCount(1, $widthRows, "{$sku} shows one paper width.");
            $this->assertStringStartsWith($width, $widthRows[0]['value']);
            $this->assertTrue($roll->category->drawsImages());
        }

        $this->assertTrue(Category::where('slug', 'thermal-labels')->sole()->drawsImages(), 'Inherited from Etiketka va ribbonlar.');
        $this->assertFalse(Category::where('slug', 'receipt-printers')->sole()->drawsImages());
        $printer = Product::where('sku', 'XP-58IIH-U')->with(['category.parent', 'specValues'])->sole();
        $this->assertContains('paper_width', array_column(app(ProductSpecs::class)->rows($printer), 'key'), 'Printers keep their 58/80 width select.');
    }

    public function test_the_saas_products_have_calculator_rates_and_from_prices(): void
    {
        $calculator = app(SaasCalculator::class);
        $expected = ['SAAS-VPS' => 286_000, 'SAAS-1C' => 590_000, 'SAAS-BKP' => 180_000];

        foreach ($expected as $sku => $fromPrice) {
            $product = Product::where('sku', $sku)->sole();

            $this->assertTrue($calculator->isCalculable($product), $sku);
            $this->assertSame($fromPrice, $product->saas_from_price, $sku);
            $this->assertSame($fromPrice, $calculator->fromPrice($product), $sku);
        }

        $vps = Product::where('sku', 'SAAS-VPS')->sole();
        $this->assertSame(['office', 'one_c_10', 'web'], array_column($calculator->shopPayload($vps, 'en')['presets'], 'key'));
        $this->assertSame('2 vCPU · 4 GB RAM · 80 GB SSD · Linux · 1 oy', $calculator->defaultQuote($vps)->configurationText('uz'));
        $this->assertStringStartsWith('Bulutli server (VPS)', $vps->name);
        $this->assertSame(0, Product::whereNotNull('saas_pricing')->whereNotIn('sku', array_keys($expected))->count());
    }

    public function test_the_catalog_is_auto_id_with_a_category_tree_and_specs(): void
    {
        $this->assertFalse(Product::where('name', 'like', '%toner%')->orWhere('name', 'like', '%kartrij%')->exists(), 'Office catalog left over.');
        $this->assertFalse(Brand::whereIn('name', ['Katun', 'SvetoCopy', 'Double A', 'UzPaper', 'Kyocera'])->exists());
        // 2026-10-29: receipt printers + paper are their own top-level group; kiosks, banknote counters, bill
        // validators, servers, PCs and SaaS were added (16 groups).
        $this->assertSame(16, Category::whereNull('parent_id')->count());
        $this->assertTrue(Category::where('slug', 'handheld-scanners')->sole()->parent->is(Category::where('slug', 'scanners')->sole()));
        $this->assertSame(['receipt-printers', 'receipt-paper'], Category::where('slug', 'receipt')->sole()->children()->orderBy('sort')->pluck('slug')->all());
        $this->assertNull(Category::where('slug', 'receipt')->sole()->parent_id);
        $this->assertSame(0, Category::whereNull('name_translations')->count(), 'Every category has uz/ru/en names.');
        $this->assertSame('Чековые принтеры', Category::where('slug', 'receipt')->sole()->displayName('ru'));
        foreach (['kiosks', 'counters', 'validators', 'servers', 'pcs', 'saas'] as $group) {
            $this->assertGreaterThanOrEqual(3, Product::whereHas('category', fn ($query) => $query->whereHas('parent', fn ($parent) => $parent->where('slug', $group)))->count(), "Group {$group} has too few products.");
        }
        $this->assertSame(0, Product::whereHas('category', fn ($query) => $query->whereNull('parent_id'))->count(), 'Products sit in sub-categories.');

        $printer = Product::where('sku', 'ZD4A042-30EM00EZ')->sole();
        $ribbon = Product::where('sku', 'ML-RW-110300-O')->sole();
        $label = Product::where('sku', 'ML-TE-5840-700')->sole();
        $threeAcross = Product::where('sku', 'ML-TE-3020-3X')->sole()->labelSpec;

        $this->assertTrue($label->labelSpec->fitsPrinter($printer->labelPrinterSpec));
        $this->assertTrue($ribbon->ribbonSpec->fitsPrinter($printer->labelPrinterSpec));
        $this->assertSame(['61.0', '97.0', 3, '30.0'], [$label->labelSpec->roll_width_mm, $threeAcross->roll_width_mm, $threeAcross->columns, $threeAcross->width_mm]);
        $this->assertTrue($printer->is_serialized);
        $this->assertSame(12, $printer->warranty_months);
        $this->assertSame(['consumable', false, 'roll', '10.000', '10.000'], [$label->kind->value, $label->is_serialized, $label->unit, $label->min_order_qty, $label->pack_qty]);
        $this->assertSame(0, Product::where('is_serialized', true)->where('kind', '!=', ProductKind::Equipment)->count());

        $scanner = Product::where('sku', '1470G2D-2USB-1-R')->sole();
        $this->assertSame(['scan_type', 'connection', 'form_factor', 'ip_rating', 'interfaces'], $scanner->category->effectiveSpecAttributes()->pluck('key')->all());
        $this->assertTrue($scanner->specValues()->whereHas('productAttribute', fn ($query) => $query->where('key', 'connection'))->where('value_text', 'wired')->exists());
        $this->assertTrue(ProductCompatibility::whereNull('compatible_product_id')->whereNotNull('model_key')->exists(), 'No free-text compatible model.');
    }

    public function test_purchasing_and_service_settings_follow_the_recorded_decisions(): void
    {
        // S14: which conditions get a pre-sale test is config (R2), not a setting; Settings → Xizmat holds the diagnosis
        // product and the intake receipt texts (R8).
        $this->assertSame(['used', 'refurbished'], config('crm.service.pre_sale_testing_required_for'));
        $this->assertFalse(Setting::where('key', 'service.pre_sale_testing_required_for')->exists());
        $this->assertSame('SRV-DIAG', ServiceSettings::diagnosisProduct()?->sku);
        $this->assertNotNull(ServiceSettings::feeText('ru'));
        $this->assertNotNull(ServiceSettings::storageText('en'));

        $threshold = Setting::where('key', 'purchase_orders.approval_threshold_uzs')->sole()->value;
        $autoApproved = PurchaseOrder::whereNotNull('approved_at')->whereNull('approved_by')->get();

        $this->assertNotEmpty($autoApproved, 'No auto-approved purchase order under the threshold.');
        $autoApproved->each(fn (PurchaseOrder $purchaseOrder) => $this->assertLessThanOrEqual(
            $threshold,
            (float) $purchaseOrder->total,
            "{$purchaseOrder->number} is above the threshold but has no approver.",
        ));
    }

    public function test_running_it_again_is_a_no_op(): void
    {
        $counts = [Company::count(), Offer::count(), Order::count(), User::count()];

        $this->seed(SampleDataSeeder::class);

        $this->assertSame($counts, [Company::count(), Offer::count(), Order::count(), User::count()]);
    }
}
