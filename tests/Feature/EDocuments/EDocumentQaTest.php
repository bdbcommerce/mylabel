<?php

namespace Tests\Feature\EDocuments;

use App\Enums\EDocumentStatus;
use App\Enums\EDocumentType;
use App\Enums\IntegrationSystem;
use App\Livewire\Crm\Deliveries\Show as DeliveryShow;
use App\Livewire\Crm\EDocuments\Show;
use App\Livewire\Crm\Invoices\Show as InvoiceShow;
use App\Livewire\Crm\Orders\Index as OrdersIndex;
use App\Models\EDocument;
use App\Models\SyncCursor;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\StatusRecorder;
use App\Services\EDocuments\Drivers\FakeEDocumentDriver;
use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentDisplay;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentImporter;
use App\Services\EDocuments\EDocumentMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * QA additions for S13b: dedupe without a roaming id, re-matching when a host gets its 1C number later, the 60-day
 * re-match window, the cursor held on a failed save, role refusals on direct Livewire calls, scope unchanged for
 * sales managers, money hidden from non-finance viewers, the annul reminder rule and the amount tolerance.
 */
class EDocumentQaTest extends TestCase
{
    use EDocumentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpEDocuments();
    }

    public function test_two_operators_without_a_roaming_id_dedupe_by_type_number_date_and_stir(): void
    {
        $hippo = new FakeEDocumentDriver('hippo');
        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([$this->operator1, $hippo]));

        $this->operator1->put($this->eDoc('didox-1', '000777'));
        $hippo->put($this->eDoc('hippo-1', '777'));
        $this->sync()->run();

        $this->assertSame(1, EDocument::count(), 'Same type + number + date + STIR from two operators must be one row.');
        $this->assertSame(['didox' => 'didox-1', 'hippo' => 'hippo-1'], EDocument::sole()->operator_refs);
    }

    public function test_an_unmatched_document_is_matched_once_its_delivery_gets_the_1c_number(): void
    {
        $delivery = $this->deliver($this->mixedOrder(), $this->printer, 1);
        $this->operator1->put($this->eDoc('d-1', '501'));
        $this->sync()->run();
        $this->assertNull(EDocument::sole()->linkable_id);

        $delivery->forceFill(['external_1c_id' => 'x', 'external_1c_number' => '00501'])->save();
        $this->sync()->run();

        $this->assertSame($delivery->id, EDocument::sole()->linkable_id);
    }

    public function test_unmatched_documents_older_than_60_days_are_not_rematched(): void
    {
        $document = EDocument::factory()->create(['buyer_tax_id' => $this->annualClient->tax_id, 'number' => '502', 'number_key' => '502']);
        EDocument::query()->whereKey($document->id)->update(['created_at' => now()->subDays(61)]);
        $this->shippedDelivery('502');

        $this->sync()->run();

        $this->assertNull($document->fresh()->linkable_id);
    }

    public function test_a_failed_save_holds_the_cursor_and_the_rest_still_import(): void
    {
        SyncCursor::create(['system' => IntegrationSystem::EDocuments, 'entity' => 'didox', 'cursor' => 'before']);
        $this->app->bind(EDocumentImporter::class, fn ($app) => new class($app->make(StatusRecorder::class), $app->make(EDocumentMatcher::class)) extends EDocumentImporter
        {
            public function import(string $operator, EDocumentData $data): array
            {
                if ($data->number === 'BAD') {
                    throw new RuntimeException('boom');
                }

                return parent::import($operator, $data);
            }
        });

        $this->operator1->put($this->eDoc('d-1', 'BAD'));
        $this->operator1->put($this->eDoc('d-2', '600'));
        $log = $this->sync()->run();

        $this->assertSame(1, EDocument::count());
        $this->assertSame(1, $log->records_failed);
        $this->assertSame('before', SyncCursor::where('entity', 'didox')->value('cursor'));
    }

    public function test_roles_without_manage_cannot_call_link_unlink_or_check_now_directly(): void
    {
        $delivery = $this->shippedDelivery('700');
        $invoice = $this->issuedInvoice($delivery);
        EDocument::factory()->linkedTo($delivery)->create();
        $technician = User::factory()->create()->assignRole('technical-service');

        // Sales manager owns the order: opens the pages, but Check now is refused.
        Livewire::actingAs($this->salesManager)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertDontSee('data-action="check-e-documents"', false)
            ->call('checkEDocumentsNow')->assertForbidden();
        Livewire::actingAs($technician)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->call('checkEDocumentsNow')->assertForbidden();
        Livewire::actingAs($this->operator)->test(DeliveryShow::class, ['delivery' => $delivery])
            ->call('checkEDocumentsNow')->assertForbidden();

        // E-document page itself: mount is refused for every non-finance role.
        $document = EDocument::factory()->create(['buyer_tax_id' => $this->annualClient->tax_id]);
        foreach ([$this->salesManager, $this->operator, $technician, $this->courier] as $user) {
            Livewire::actingAs($user)->test(Show::class, ['eDocument' => $document])->assertForbidden();
        }
    }

    public function test_the_courier_gets_no_e_document_data_and_cannot_check_now(): void
    {
        $order = $this->mixedOrder();
        $line = $order->items()->where('product_id', $this->printer->id)->value('id');
        $deliveries = app(DeliveryWorkflow::class);
        $delivery = $deliveries->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $line, 'qty' => 1]], 'method' => 'courier', 'assigned_user_id' => $this->courier->id])['delivery'];
        $delivery->forceFill(['assigned_user_id' => $this->courier->id])->save();
        $delivery = $deliveries->complete($delivery->fresh(), $this->operator, ['recipient_name' => 'D', 'accepted' => [$delivery->items->sole()->id => 1]])->fresh();
        $document = EDocument::factory()->rejected('Rad etildi QA')->linkedTo($delivery)->create();

        $response = $this->actingAs($this->courier)->get(route('crm.deliveries.show', $delivery));
        if ($response->status() === 200) {
            $response->assertDontSee($document->number)->assertDontSee('Rad etildi QA')->assertDontSee('data-e-documents-section', false);
        }

        Livewire::actingAs($this->courier)->test(DeliveryShow::class, ['delivery' => $delivery])
            ->assertDontSee($document->number)
            ->call('checkEDocumentsNow')->assertForbidden();
    }

    public function test_sales_manager_scope_is_unchanged_and_shows_no_money_or_e_doc_links(): void
    {
        $delivery = $this->shippedDelivery('800');
        $invoice = $this->issuedInvoice($delivery);
        $document = EDocument::factory()->signed()->linkedTo($delivery)->create(['total' => 98_765_432]);

        Livewire::actingAs($this->salesManager)->test(InvoiceShow::class, ['invoice' => $invoice])
            ->assertSee($document->number)
            ->assertDontSee('98 765 432')
            ->assertDontSee(route('crm.e-documents.show', $document));

        $this->actingAs($this->otherManager)->get(route('crm.invoices.show', $invoice))->assertNotFound();
        $this->actingAs($this->otherManager)->get(route('crm.deliveries.show', $delivery))->assertForbidden();

        // The order list's Rejected chip respects the own-records scope.
        EDocument::factory()->rejected()->linkedTo($this->shippedDelivery('801'))->create();
        Livewire::actingAs($this->otherManager)->test(OrdersIndex::class)->call('filterByStatus', 'e-rejected')
            ->assertDontSee($delivery->order->number);
    }

    public function test_a_document_cancelled_at_the_operator_stops_deciding_the_badge(): void
    {
        $delivery = $this->shippedDelivery('900');
        $this->operator1->put($this->eDoc('d-1', '900'));
        $this->sync()->run();
        $this->assertCount(1, EDocumentDisplay::current($delivery->fresh()));

        $this->operator1->put($this->eDoc('d-1', '900', ['status' => EDocumentStatus::Cancelled, 'rawStatus' => '6', 'actionAt' => CarbonImmutable::now()]));
        $this->sync()->run();

        $this->assertSame(EDocumentStatus::Cancelled, EDocument::sole()->status);
        $this->assertCount(0, EDocumentDisplay::current($delivery->fresh()));
    }

    public function test_the_annul_reminder_hides_once_another_active_invoice_of_the_delivery_exists(): void
    {
        $delivery = $this->shippedDelivery('950');
        $invoice = $this->issuedInvoice($delivery);
        EDocument::factory()->signed()->linkedTo($delivery)->create();

        $this->workflow()->cancel($invoice, $this->finance, 'QA');
        $this->assertNotNull(EDocumentDisplay::annulReminderFor($invoice->fresh()));

        $this->issuedInvoice($delivery->fresh());
        $this->assertNull(EDocumentDisplay::annulReminderFor($invoice->fresh()));
    }

    public function test_the_amount_note_allows_one_som_per_line(): void
    {
        $delivery = $this->shippedDelivery('960');
        $invoice = $this->issuedInvoice($delivery);
        $lines = $invoice->items()->count();
        $document = EDocument::factory()->linkedTo($delivery)->create(['total' => (float) $invoice->total + $lines]);
        $this->assertFalse(EDocumentDisplay::amountDiffers($document, $invoice));

        $document->total = (float) $invoice->total + $lines + 1;
        $this->assertTrue(EDocumentDisplay::amountDiffers($document, $invoice));
    }

    public function test_a_hand_link_to_another_clients_delivery_through_livewire_is_refused(): void
    {
        $foreignOrder = $this->acceptedOrder($this->perOrderClient, [[$this->printer, 1]]);
        $foreign = $this->deliver($foreignOrder, $this->printer, 1);
        $document = EDocument::factory()->create(['buyer_tax_id' => $this->annualClient->tax_id, 'type' => EDocumentType::Faktura]);

        Livewire::actingAs($this->finance)->test(Show::class, ['eDocument' => $document])
            ->assertDontSee($foreign->number)
            ->call('linkTo', 'delivery:'.$foreign->id)
            ->assertReturned(__('e_documents.errors.stir_mismatch', ['stir' => $this->annualClient->tax_id, 'host_stir' => $this->perOrderClient->tax_id]));

        $this->assertNull($document->fresh()->linkable_id);
    }

    public function test_listed_operators_without_credentials_are_not_configured(): void
    {
        config([
            'e_documents.operators' => ['didox', 'hippo'],
            'e_documents.drivers.didox.base_url' => 'https://didox.test', 'e_documents.drivers.didox.token' => null,
            'e_documents.drivers.hippo.base_url' => null, 'e_documents.drivers.hippo.token' => 'x',
        ]);

        $this->assertFalse((new EDocumentDrivers)->isConfigured());
    }
}
