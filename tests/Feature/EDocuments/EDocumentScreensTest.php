<?php

namespace Tests\Feature\EDocuments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EDocumentLinkSource;
use App\Enums\EDocumentStatus;
use App\Jobs\RunEDocumentSync;
use App\Livewire\Crm\Deliveries\Index as DeliveriesIndex;
use App\Livewire\Crm\Deliveries\Show as DeliveryShow;
use App\Livewire\Crm\EDocuments\Index;
use App\Livewire\Crm\EDocuments\Show;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Livewire\Crm\Invoices\Index as InvoicesIndex;
use App\Livewire\Crm\Invoices\Show as InvoiceShow;
use App\Livewire\Crm\Orders\Index as OrdersIndex;
use App\Livewire\Crm\Orders\Show as OrderShow;
use App\Models\EDocument;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\EDocuments\Drivers\FakeEDocumentDriver;
use App\Services\EDocuments\EDocumentDisplay;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentLinks;
use App\Services\Telegram\NavBadges;
use Carbon\CarbonImmutable;
use Database\Seeders\EDocumentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S13b screens: the e-documents list and page (admin, finance), link / unlink by hand, badges on client invoices,
 * deliveries and orders for everyone who can open them (never couriers, never money on deliveries), "Check now",
 * the Rejected filters, the cancel warning (Q8) and the sync page line.
 */
class EDocumentScreensTest extends TestCase
{
    use EDocumentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpEDocuments();
    }

    public function test_only_admin_and_finance_open_the_e_documents_screens(): void
    {
        $document = EDocument::factory()->create();

        foreach ([$this->admin, $this->finance] as $user) {
            $this->actingAs($user)->get(route('crm.e-documents'))->assertOk()->assertSee(__('e_documents.list.title'));
            $this->actingAs($user)->get(route('crm.e-documents.show', $document))->assertOk()->assertSee($document->number);
        }

        $technician = User::factory()->create()->assignRole('technical-service');
        $purchaser = User::factory()->create()->assignRole('purchase-manager');

        foreach ([$this->salesManager, $this->operator, $this->courier, $technician, $purchaser] as $user) {
            $this->actingAs($user)->get(route('crm.e-documents'))->assertForbidden();
            $this->actingAs($user)->get(route('crm.e-documents.show', $document))->assertForbidden();
        }
    }

    public function test_the_sidebar_badge_counts_unmatched_documents_for_admin_and_finance_only(): void
    {
        EDocument::factory()->count(2)->create();
        EDocument::factory()->cancelled()->create();
        EDocument::factory()->linkedTo($this->shippedDelivery('1'))->create();

        $this->assertSame(2, app(NavBadges::class)->for($this->finance)['e-documents'] ?? null);
        $this->assertArrayNotHasKey('e-documents', app(NavBadges::class)->for($this->salesManager));
    }

    public function test_the_list_defaults_to_unmatched_and_has_the_chips(): void
    {
        $unmatched = EDocument::factory()->create();
        $rejected = EDocument::factory()->rejected()->linkedTo($this->shippedDelivery('РТ-000902'))->create();
        $stopped = EDocument::factory()->trackingStopped()->linkedTo($this->shippedDelivery('РТ-000903'))->create();

        Livewire::actingAs($this->finance)->test(Index::class)
            ->assertSee($unmatched->number)->assertDontSee($rejected->number)
            ->call('choose', 'rejected')->assertSee($rejected->number)->assertDontSee($unmatched->number)
            ->call('choose', 'stopped')->assertSee($stopped->number)->assertDontSee($rejected->number)
            ->call('choose', 'all')->assertSee($unmatched->number)->assertSee($rejected->number);
    }

    public function test_finance_links_an_unmatched_document_by_hand_with_history_on_both_sides(): void
    {
        $delivery = $this->shippedDelivery('РТ-7');
        $document = EDocument::factory()->create(['buyer_tax_id' => $this->annualClient->tax_id, 'number' => 'other']);

        Livewire::actingAs($this->finance)->test(Show::class, ['eDocument' => $document])
            ->assertSee($delivery->number)
            ->call('linkTo', 'delivery:'.$delivery->id)
            ->assertReturned(null)
            ->assertSee(__('e_documents.link.flash', ['host' => $delivery->number]));

        $document->refresh();
        $this->assertSame($delivery->id, $document->linkable_id);
        $this->assertSame(EDocumentLinkSource::Manual, $document->link_source);
        $this->assertSame($this->finance->id, $document->linked_by);
        $this->assertDatabaseHas('document_status_history', ['documentable_type' => 'e_document', 'documentable_id' => $document->id, 'event' => DocumentHistoryEvent::EDocumentLinked->value, 'user_id' => $this->finance->id]);
        $this->assertDatabaseHas('document_status_history', ['documentable_type' => 'delivery', 'documentable_id' => $delivery->id, 'event' => DocumentHistoryEvent::EDocumentLinked->value]);
    }

    public function test_a_different_stir_is_refused_and_a_waybill_never_links_to_an_invoice(): void
    {
        $delivery = $this->shippedDelivery('9');
        $invoice = $this->issuedInvoice($delivery);
        $links = app(EDocumentLinks::class);

        $foreign = EDocument::factory()->create(['buyer_tax_id' => $this->perOrderClient->tax_id]);
        $this->assertNotNull(EDocumentLinks::refusal($foreign, $delivery));

        try {
            $links->link($foreign, $delivery, $this->finance);
            $this->fail('A different STIR must be refused.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertStringContainsString($this->perOrderClient->tax_id, $exception->getMessage());
        }

        $waybill = EDocument::factory()->ttn()->create(['buyer_tax_id' => $this->annualClient->tax_id]);
        $this->assertSame(__('e_documents.errors.ttn_delivery_only'), EDocumentLinks::refusal($waybill, $invoice));

        Livewire::actingAs($this->finance)->test(Show::class, ['eDocument' => $waybill])
            ->assertSee($delivery->number)
            ->assertDontSee('client_invoice:'.$invoice->id);
    }

    public function test_unlink_needs_a_reason_and_puts_the_document_back_to_unmatched(): void
    {
        $delivery = $this->shippedDelivery('10');
        $document = EDocument::factory()->signed()->linkedTo($delivery)->create();

        Livewire::actingAs($this->admin)->test(Show::class, ['eDocument' => $document])
            ->call('unlinkDocument', '   ')->assertReturned(__('crm.confirm.reason_required'))
            ->call('unlinkDocument', 'Notoʻgʻri yetkazib berish')->assertReturned(null);

        $document->refresh();
        $this->assertNull($document->linkable_id);
        $this->assertFalse($document->is_current);
        $this->assertDatabaseHas('document_status_history', ['documentable_type' => 'delivery', 'documentable_id' => $delivery->id, 'event' => DocumentHistoryEvent::EDocumentUnlinked->value, 'comment' => 'Notoʻgʻri yetkazib berish']);
        $this->assertSame([], EDocumentDisplay::current($delivery->fresh())->all());
    }

    public function test_the_invoice_shows_its_deliverys_signed_e_faktura_with_the_tashkent_time(): void
    {
        $delivery = $this->shippedDelivery('11');
        $invoice = $this->issuedInvoice($delivery);
        EDocument::factory()->linkedTo($delivery)->create([
            'status' => EDocumentStatus::Signed, 'signed_at' => CarbonImmutable::parse('2026-11-20 14:30', 'Asia/Tashkent'), 'total' => 999,
        ]);
        $badge = __('e_documents.type.faktura').': '.__('e_documents.badge.signed').' · 20.11.2026 14:30';

        Livewire::actingAs($this->finance)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertSee($badge)
            ->assertSee(__('e_documents.amount_differs', ['invoice' => $invoice->number]))
            ->assertSee('data-e-documents-section', false);

        // Operator opens invoices but holds no e-documents.view: badge yes, total / amount note no, no Check now.
        Livewire::actingAs($this->operator)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertSee($badge)
            ->assertDontSee(__('e_documents.amount_differs', ['invoice' => $invoice->number]))
            ->assertDontSee('data-action="check-e-documents"', false);
    }

    public function test_delivery_screens_show_the_badge_without_money_and_couriers_see_nothing(): void
    {
        $delivery = $this->shippedDelivery('12');
        $document = EDocument::factory()->ttn()->rejected('Yuk xati notoʻgʻri')->linkedTo($delivery)->create(['total' => 12_345_678]);

        Livewire::actingAs($this->admin)->test(DeliveryShow::class, ['delivery' => $delivery])
            ->assertSee(__('e_documents.type.ttn').': '.__('e_documents.badge.rejected'))
            ->assertSee('Yuk xati notoʻgʻri')
            ->assertDontSee('12 345 678');

        $html = view('livewire.crm.deliveries.partials.badges', ['delivery' => $delivery->fresh(), 'courier' => true])->render();
        $this->assertStringNotContainsString('data-e-document-badge', $html);
        $this->assertStringNotContainsString($document->number, $html);
    }

    public function test_the_order_badge_shows_the_worst_state_with_counts_to_its_sales_manager(): void
    {
        $order = $this->mixedOrder();
        $first = $this->deliver($order, $this->printer, 1);
        $second = $this->deliver($order, $this->printer, 1);
        EDocument::factory()->signed()->linkedTo($first)->create();
        EDocument::factory()->rejected()->linkedTo($second)->create();

        Livewire::actingAs($this->salesManager)->test(OrderShow::class, ['order' => $order])
            ->assertSee(__('e_documents.order.rejected', ['count' => 1]))
            ->assertSee('data-order-e-documents', false);
    }

    public function test_the_rejected_filters_on_orders_deliveries_and_invoices(): void
    {
        $order = $this->mixedOrder();
        $rejected = $this->deliver($order, $this->printer, 1);
        $rejectedInvoice = $this->issuedInvoice($rejected);
        EDocument::factory()->rejected()->linkedTo($rejected)->create();

        $otherOrder = $this->acceptedOrder($this->annualClient, [[$this->toner, 1]]);
        $fine = $this->deliver($otherOrder, $this->toner, 1);
        $fineInvoice = $this->issuedInvoice($fine);
        EDocument::factory()->signed()->linkedTo($fine)->create();

        Livewire::actingAs($this->admin)->test(OrdersIndex::class)->call('filterByStatus', 'e-rejected')
            ->assertSee($order->number)->assertDontSee($otherOrder->number);
        Livewire::actingAs($this->admin)->test(DeliveriesIndex::class)->call('toggleFilter', 'e_rejected')
            ->assertSee($rejected->number)->assertDontSee($fine->number);
        Livewire::actingAs($this->finance)->test(InvoicesIndex::class)->call('toggleFilter', 'e_rejected')
            ->assertSee($rejectedInvoice->number)->assertDontSee($fineInvoice->number);
    }

    public function test_check_now_reads_waiting_documents_once_without_restarting_the_60_days(): void
    {
        $delivery = $this->shippedDelivery('13');
        $invoice = $this->issuedInvoice($delivery);
        $document = EDocument::factory()->trackingStopped()->linkedTo($delivery)->create(['operator_document_id' => 'd-13']);
        $this->operator1->putQuietly($this->eDoc('d-13', '13', ['sentAt' => CarbonImmutable::now()->subDays(65)]));

        Livewire::actingAs($this->finance)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertSee('data-action="check-e-documents"', false)
            ->call('checkEDocumentsNow')
            ->assertSet('notice', __('e_documents.check.unchanged'));

        $this->assertSame(1, $this->operator1->findCalls);
        $this->assertNotNull($document->fresh()->tracking_stopped_at, 'Check now keeps tracking stopped.');

        $this->operator1->putQuietly($this->eDoc('d-13', '13', ['status' => EDocumentStatus::Signed, 'actionAt' => CarbonImmutable::now()]));
        Livewire::actingAs($this->admin)->test(DeliveryShow::class, ['delivery' => $delivery])->call('checkEDocumentsNow');
        $this->assertSame(EDocumentStatus::Signed, $document->fresh()->status);

        Livewire::actingAs($this->operator)->test(InvoiceShow::class, ['invoice' => $invoice])->call('checkEDocumentsNow')->assertForbidden();
    }

    public function test_cancelling_an_invoice_with_a_signed_e_faktura_warns_and_reminds_but_is_not_blocked(): void
    {
        $delivery = $this->shippedDelivery('14');
        $invoice = $this->issuedInvoice($delivery);
        $document = EDocument::factory()->signed()->linkedTo($delivery)->create();
        $this->assertSame($document->id, EDocumentDisplay::signedFakturaFor($invoice)?->id);

        // The Cancel dialog's note (JSON inside x-on:click) carries the warning.
        Livewire::actingAs($this->finance)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertSee('mijoz tomonidan imzolangan. Bekor qilgandan', false)
            ->call('cancelInvoice', 'Mijoz bilan kelishildi')
            ->assertReturned(null)
            ->assertSee(__('e_documents.annul.body_signed', ['type' => __('e_documents.type.faktura'), 'number' => $document->number]));

        $this->assertSame('cancelled', $invoice->fresh()->status->value);
    }

    public function test_the_sync_page_has_an_e_documents_line(): void
    {
        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([new FakeEDocumentDriver(configured: false)]));
        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->assertSee(__('e_documents.sync.label'))
            ->assertSee(__('e_documents.sync.direction'))
            ->assertSee('data-e-not-configured', false)
            ->call('syncEDocumentsNow')->assertReturned(__('crm.sync.not_configured_line'));

        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([$this->operator1]));
        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->assertDontSee('data-e-not-configured', false)
            ->call('syncEDocumentsNow')->assertReturned(null);
        Queue::assertPushed(RunEDocumentSync::class);
    }

    public function test_check_now_is_hidden_without_a_configured_operator_and_a_waybill_never_shows_the_amount_note(): void
    {
        $delivery = $this->shippedDelivery('15');
        $invoice = $this->issuedInvoice($delivery);
        EDocument::factory()->ttn()->linkedTo($delivery)->create(['total' => 1]);
        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([new FakeEDocumentDriver(configured: false)]));

        Livewire::actingAs($this->finance)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertDontSee('data-action="check-e-documents"', false)
            ->assertDontSee('data-amount-differs', false)
            ->call('checkEDocumentsNow')
            ->assertHasErrors('transition')
            ->assertSet('notice', null);
    }

    public function test_the_tracking_stopped_badge_on_the_e_document_page_starts_with_a_capital(): void
    {
        $document = EDocument::factory()->trackingStopped()->create();

        Livewire::actingAs($this->finance)->test(Show::class, ['eDocument' => $document])
            ->assertSee(__('e_documents.status_stopped', ['days' => 60]))
            ->assertDontSee(__('e_documents.badge.stopped', ['days' => 60]));
    }

    public function test_the_demo_seeder_runs(): void
    {
        $this->shippedDelivery('РТ-000501');

        $this->seed(EDocumentSeeder::class);

        $this->assertGreaterThan(3, EDocument::count());
        $this->assertGreaterThan(0, EDocument::query()->whereNotNull('linkable_id')->where('is_current', true)->count());
        $this->assertGreaterThan(0, EDocument::query()->unmatched()->count());
    }
}
