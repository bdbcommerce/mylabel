<?php

namespace Tests\Feature\EDocuments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\EDocumentLinkSource;
use App\Enums\EDocumentStatus;
use App\Enums\EDocumentSubtype;
use App\Enums\EDocumentType;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Jobs\RunEDocumentSync;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\EDocument;
use App\Models\IntegrationLog;
use App\Models\SyncCursor;
use App\Services\EDocuments\Drivers\FakeEDocumentDriver;
use App\Services\EDocuments\EDocumentDrivers;
use App\Services\EDocuments\EDocumentLinks;
use App\Services\EDocuments\EDocumentSync;
use App\Services\EDocuments\NumberKey;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * S13b: reading e-documents from the operator (read only), matching them to deliveries / client invoices by 1C number
 * + client STIR (Q7), the 15-minute poll with its 60-day stop (Q6), and the operator drivers.
 */
class EDocumentSyncTest extends TestCase
{
    use EDocumentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->setUpEDocuments();
    }

    public function test_number_keys_ignore_case_spaces_and_leading_zeros(): void
    {
        $this->assertSame('123', NumberKey::from(' 000123 '));
        $this->assertSame('рт-000123', NumberKey::from('РТ- 000123'));
        $this->assertSame('0', NumberKey::from('0000'));
    }

    public function test_discovery_imports_documents_and_matches_the_delivery_by_1c_number_and_stir(): void
    {
        $delivery = $this->shippedDelivery('000123');
        $this->operator1->put($this->eDoc('d-1', '123'));

        $log = $this->sync()->run();

        $document = EDocument::sole();
        $this->assertSame(IntegrationLogStatus::Success, $log->status);
        $this->assertSame(IntegrationSystem::EDocuments, $log->system);
        $this->assertSame(1, $log->records_created);
        $this->assertTrue(Str::isUlid($document->id));
        $this->assertSame('delivery', $document->linkable_type);
        $this->assertSame($delivery->id, $document->linkable_id);
        $this->assertSame(EDocumentLinkSource::Auto, $document->link_source);
        $this->assertTrue($document->is_current);
        $this->assertSame($this->annualClient->id, $document->company_id);
        $this->assertDatabaseHas('document_status_history', ['documentable_type' => 'e_document', 'documentable_id' => $document->id, 'from_status' => null, 'to_status' => 'waiting']);
        $this->assertDatabaseHas('document_status_history', ['documentable_type' => 'e_document', 'documentable_id' => $document->id, 'event' => DocumentHistoryEvent::EDocumentMatched->value]);
        $this->assertDatabaseHas('document_status_history', ['documentable_type' => 'delivery', 'documentable_id' => $delivery->id, 'event' => DocumentHistoryEvent::EDocumentMatched->value]);
        $this->assertSame('fake-cursor-1', SyncCursor::where('system', IntegrationSystem::EDocuments)->where('entity', 'didox')->value('cursor'));
    }

    public function test_a_delivery_hit_wins_over_an_invoice_with_the_same_number(): void
    {
        $delivery = $this->shippedDelivery('555');
        $invoice = $this->issuedInvoice($delivery);
        $invoice->forceFill(['external_1c_number' => '555'])->save();

        $this->operator1->put($this->eDoc('d-1', '555'));
        $this->sync()->run();

        $this->assertSame($delivery->id, EDocument::sole()->linkable_id);
    }

    public function test_an_e_act_of_a_service_only_invoice_matches_by_the_invoice_1c_number(): void
    {
        $order = $this->serviceOnlyOrder();
        $draft = $this->workflow()->createForServices($order, $this->finance);
        $invoice = $this->workflow()->issue($draft, $this->finance)->fresh();
        $invoice->forceFill(['external_1c_id' => 'inv-1', 'external_1c_number' => 'СЧ-000777'])->save();

        $this->operator1->put($this->eDoc('a-1', 'сч-000777', ['type' => EDocumentType::Act]));
        $this->sync()->run();

        $document = EDocument::sole();
        $this->assertSame('client_invoice', $document->linkable_type);
        $this->assertSame($invoice->id, $document->linkable_id);
    }

    public function test_a_waybill_never_matches_an_invoice(): void
    {
        $delivery = $this->shippedDelivery('900');
        $invoice = $this->issuedInvoice($delivery);
        $invoice->forceFill(['external_1c_number' => '901'])->save();

        $this->operator1->put($this->eDoc('t-1', '901', ['type' => EDocumentType::Ttn]));
        $this->sync()->run();

        $this->assertNull(EDocument::sole()->linkable_id);
    }

    public function test_another_clients_stir_or_an_unknown_stir_stays_unmatched(): void
    {
        $this->shippedDelivery('321');
        $this->operator1->put($this->eDoc('d-1', '321', ['buyerTaxId' => $this->perOrderClient->tax_id]));
        $this->operator1->put($this->eDoc('d-2', '321', ['buyerTaxId' => '399999999']));

        $this->sync()->run();

        $this->assertSame(2, EDocument::query()->unmatched()->count());
    }

    public function test_several_hits_pick_the_one_of_the_documents_year_else_stay_unmatched(): void
    {
        $old = $this->shippedDelivery('42');
        $old->forceFill(['delivered_at' => now()->subYear()])->save();
        $current = $this->shippedDelivery('42');

        $this->operator1->put($this->eDoc('d-1', '42'));
        $this->sync()->run();
        $this->assertSame($current->id, EDocument::sole()->linkable_id);

        $this->shippedDelivery('42');
        $this->operator1->put($this->eDoc('d-2', '42', ['documentDate' => CarbonImmutable::today()->subDay()]));
        $this->sync()->run();
        $this->assertNull(EDocument::where('operator_document_id', 'd-2')->value('linkable_id'));
    }

    public function test_branch_cards_with_the_same_stir_are_all_searched(): void
    {
        $branch = Company::factory()->create(['tax_id' => $this->annualClient->tax_id, 'legal_name' => 'Branch', 'price_type_id' => $this->priceType->id]);
        $order = $this->acceptedOrder($branch, [[$this->toner, 1]]);
        $delivery = $this->deliver($order, $this->toner, 1);
        $delivery->forceFill(['external_1c_number' => 'B-7'])->save();

        $this->operator1->put($this->eDoc('d-1', 'b-7'));
        $this->sync()->run();

        $this->assertSame($delivery->id, EDocument::sole()->linkable_id);
    }

    public function test_status_changes_are_recorded_with_the_operator_time_and_polling_reads_only_waiting_documents(): void
    {
        $this->shippedDelivery('77');
        $this->operator1->put($this->eDoc('d-1', '77'));
        $this->sync()->run();

        $signedAt = CarbonImmutable::parse('2026-11-20 14:30:00');
        $this->operator1->putQuietly($this->eDoc('d-1', '77', ['status' => EDocumentStatus::Signed, 'rawStatus' => '3', 'actionAt' => $signedAt]));
        $log = $this->sync()->run();

        $document = EDocument::sole();
        $this->assertSame(EDocumentStatus::Signed, $document->status);
        $this->assertSame('20.11.2026 14:30', EDocument::formatTime($document->signed_at, $document->action_date_only));
        $this->assertSame(1, $log->records_updated);
        $this->assertDatabaseHas('document_status_history', ['documentable_id' => $document->id, 'from_status' => 'waiting', 'to_status' => 'signed', 'source' => 'system']);

        $calls = $this->operator1->findCalls;
        $this->sync()->run();
        $this->assertSame($calls, $this->operator1->findCalls, 'A signed document is no longer polled.');
    }

    public function test_a_date_only_signature_shows_without_a_time(): void
    {
        $this->operator1->put($this->eDoc('d-1', '1', ['status' => EDocumentStatus::Rejected, 'actionAt' => CarbonImmutable::parse('2026-11-19'), 'actionDateOnly' => true, 'rejectionReason' => 'Narx xato']));
        $this->sync()->run();

        $document = EDocument::sole();
        $this->assertSame('19.11.2026', EDocument::formatTime($document->actionAt(), $document->action_date_only));
        $this->assertSame('Narx xato', $document->rejection_reason);
    }

    public function test_tracking_stops_after_60_days_with_a_flag_not_a_status(): void
    {
        $this->operator1->put($this->eDoc('d-1', '1', ['sentAt' => CarbonImmutable::now()->subDays(61)]));
        $this->sync()->run();

        $document = EDocument::sole();
        $this->assertSame(EDocumentStatus::Waiting, $document->status);
        $this->assertNotNull($document->tracking_stopped_at);
        $this->assertTrue($document->isTrackingStopped());
        $this->assertDatabaseHas('document_status_history', ['documentable_id' => $document->id, 'event' => DocumentHistoryEvent::EDocumentTrackingStopped->value]);

        $calls = $this->operator1->findCalls;
        $this->sync()->run();
        $this->assertSame($calls, $this->operator1->findCalls);
    }

    public function test_a_document_re_sent_after_a_rejection_decides_the_badge(): void
    {
        $delivery = $this->shippedDelivery('88');
        $this->operator1->put($this->eDoc('d-1', '88', ['status' => EDocumentStatus::Rejected, 'sentAt' => CarbonImmutable::now()->subDays(2)]));
        $this->sync()->run();
        $this->assertSame([$delivery->id], Delivery::query()->withRejectedEDocument()->pluck('id')->all());

        $this->operator1->put($this->eDoc('d-2', '88', ['sentAt' => CarbonImmutable::now()->subHour()]));
        $this->sync()->run();

        $this->assertSame('d-2', EDocument::query()->where('is_current', true)->sole()->operator_document_id);
        $this->assertSame([], Delivery::query()->withRejectedEDocument()->pluck('id')->all());
    }

    public function test_a_re_sent_document_with_the_same_number_and_date_stays_its_own_row(): void
    {
        $this->operator1->put($this->eDoc('d-1', '88', ['status' => EDocumentStatus::Rejected]));
        $this->sync()->run();
        $this->operator1->put($this->eDoc('d-2', '88'));
        $this->sync()->run();

        $this->assertSame(2, EDocument::count(), 'Another document of the same operator is never merged (QA M1).');
    }

    public function test_a_corrected_document_marks_its_original_superseded(): void
    {
        $this->operator1->put($this->eDoc('d-1', '5', ['roamingId' => 'R-1']));
        $this->operator1->put($this->eDoc('d-2', '5', ['roamingId' => 'R-2', 'subtype' => EDocumentSubtype::Corrected, 'correctsRef' => 'R-1']));
        $this->sync()->run();

        $original = EDocument::where('operator_document_id', 'd-1')->sole();
        $this->assertSame(EDocument::where('operator_document_id', 'd-2')->value('id'), $original->superseded_by_id);
    }

    public function test_the_same_document_from_two_operators_is_one_row_with_both_ids(): void
    {
        $hippo = new FakeEDocumentDriver('hippo');
        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([$this->operator1, $hippo]));

        $this->operator1->put($this->eDoc('didox-1', '9', ['roamingId' => 'R-9']));
        $hippo->put($this->eDoc('hippo-1', '9', ['roamingId' => 'R-9']));
        $this->sync()->run();

        $document = EDocument::sole();
        $this->assertSame(['didox' => 'didox-1', 'hippo' => 'hippo-1'], $document->operator_refs);
    }

    public function test_an_unknown_operator_status_is_kept_as_waiting_and_logged(): void
    {
        $this->operator1->put($this->eDoc('d-1', '1', ['rawStatus' => '99', 'statusKnown' => false]));
        $log = $this->sync()->run();

        $this->assertSame(EDocumentStatus::Waiting, EDocument::sole()->status);
        $this->assertStringContainsString('99', (string) $log->error);
    }

    public function test_an_operator_failure_is_logged_and_keeps_the_cursor(): void
    {
        SyncCursor::create(['system' => IntegrationSystem::EDocuments, 'entity' => 'didox', 'cursor' => 'before']);
        $this->operator1->failWith('Didox xato qaytardi (HTTP 503).');

        $log = $this->sync()->run();

        $this->assertSame(IntegrationLogStatus::Failed, $log->status);
        $this->assertSame('before', SyncCursor::where('entity', 'didox')->value('cursor'));
        $this->assertNotNull(SyncCursor::where('entity', 'didox')->value('last_error'));
    }

    public function test_a_hand_unlinked_host_is_never_matched_again(): void
    {
        $delivery = $this->shippedDelivery('66');
        $this->operator1->put($this->eDoc('d-1', '66'));
        $this->sync()->run();

        app(EDocumentLinks::class)->unlink(EDocument::sole(), $this->finance, 'Boshqa yetkazib berishniki');
        $this->operator1->put($this->eDoc('d-1', '66'));
        $this->sync()->run();

        $document = EDocument::sole();
        $this->assertNull($document->linkable_id);
        $this->assertSame(['delivery:'.$delivery->id], $document->blocked_links);
    }

    public function test_not_configured_means_nothing_runs(): void
    {
        $this->app->instance(EDocumentDrivers::class, new EDocumentDrivers([new FakeEDocumentDriver(configured: false)]));

        (new RunEDocumentSync)->handle(app(EDocumentSync::class));

        $this->assertSame(0, IntegrationLog::query()->where('system', IntegrationSystem::EDocuments)->count());
        $this->assertFalse(app(EDocumentDrivers::class)->isConfigured());
    }

    public function test_the_poll_is_scheduled_every_15_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'e-documents-sync');

        $this->assertNotNull($event);
        $this->assertSame('*/15 * * * *', $event->expression);
    }
}
