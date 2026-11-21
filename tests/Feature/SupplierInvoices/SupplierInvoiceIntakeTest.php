<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\DocumentHistoryEvent;
use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Jobs\NotifyAdminsOfGoodsReceiptApproval;
use App\Jobs\NotifyAdminsOfPurchaseOrderApproval;
use App\Jobs\NotifyGoodsReceiptDecision;
use App\Jobs\NotifyPurchaseOrderDecision;
use App\Jobs\ParseSupplierInvoice;
use App\Jobs\PushGoodsReceiptToOneC;
use App\Jobs\PushPurchaseOrderToOneC;
use App\Jobs\PushSupplierInvoiceToOneC;
use App\Models\IntegrationLog;
use App\Models\SupplierInvoice;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\SupplierInvoices\InvoiceParser;
use App\Services\SupplierInvoices\InvoiceParserException;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S13 Part B: intake from the one Telegram group, the Claude reader (Http::fake, never the real API), the checks
 * after reading, the group replies (no amounts, no bank details) and "read again".
 */
class SupplierInvoiceIntakeTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    private const GROUP = -1002000000001;

    private const KEY = 'sk-ant-test-key-123';

    private const SECRET = 'webhook-secret';

    private int $updateId = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();

        // Everything but the reading runs on a fake queue; the parse job runs synchronously inside the webhook.
        Queue::fake([
            PushSupplierInvoiceToOneC::class, PushPurchaseOrderToOneC::class, PushGoodsReceiptToOneC::class,
            NotifyAdminsOfPurchaseOrderApproval::class, NotifyPurchaseOrderDecision::class,
            NotifyAdminsOfGoodsReceiptApproval::class, NotifyGoodsReceiptDecision::class,
        ]);
        Http::preventStrayRequests();

        config([
            'services.telegram.bot_token' => 'bot-token',
            'services.telegram.bot_username' => 'ResellerCrmBot',
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.invoice_group_id' => (string) self::GROUP,
            'services.anthropic.api_key' => self::KEY,
            'services.anthropic.invoice_model' => 'claude-sonnet-5-5',
        ]);

        $this->purchaser->forceFill(['telegram_chat_id' => 777001])->save();
        $this->admin->forceFill(['telegram_chat_id' => 777009])->save();
    }

    /**
     * What Claude reads from the test invoice: 2 printers + 100 label rolls of the fixture PO.
     *
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function reading(array $override = []): array
    {
        $line = fn (string $sku, string $text, float $qty, float $price, string $unit): array => [
            'text' => $text, 'sku' => $sku, 'barcode' => null, 'qty' => $qty, 'unit' => $unit, 'unit_price' => $price,
            'line_total' => $qty * $price, 'vat_rate' => 12, 'vat_amount' => round($qty * $price * 12 / 112), 'kind' => 'goods',
        ];

        return array_replace_recursive([
            'is_invoice' => true,
            'supplier' => ['name' => 'Texno Distribyutsiya MChJ', 'tax_id' => '302 678 901', 'bank_account' => self::ACCOUNT, 'bank_mfo' => self::MFO],
            'invoice' => ['number' => '1452', 'date' => today()->format('Y-m-d'), 'currency' => 'UZS', 'total' => 7_000_000, 'vat_total' => 750_000, 'purchase_order_reference' => null],
            'lines' => [$line('ZD421', 'Printer Zebra ZD421', 2, 3_000_000, 'dona'), $line('ML-58', 'Termoetiketka 58x40', 100, 10_000, 'rulon')],
            'unsure' => [],
        ], $override);
    }

    /**
     * @param  array<string, mixed>|Closure|null  $claude  a reading, or a response factory
     */
    private function fakeApis(array|Closure|null $claude = null): void
    {
        $claude ??= $this->reading();

        Http::fake([
            'api.telegram.org/file/*' => Http::response('%PDF-1.4 /Type /Page fake-bytes'),
            'api.telegram.org/*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/file_1.jpg', 'file_size' => 120_000]]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            'api.anthropic.com/*' => $claude instanceof Closure ? $claude : self::claudeReply($claude),
        ]);
    }

    /**
     * @param  array<string, mixed>  $reading
     */
    private static function claudeReply(array $reading, string $stopReason = 'end_turn')
    {
        return Http::response([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => json_encode($reading)]],
            'stop_reason' => $stopReason, 'usage' => ['input_tokens' => 1800, 'output_tokens' => 420],
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function sendToGroup(array $message, ?int $chatId = self::GROUP, string $type = 'supergroup'): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), [
            'update_id' => ++$this->updateId,
            'message' => array_merge([
                'message_id' => $this->updateId,
                'chat' => ['id' => $chatId, 'type' => $type, 'title' => 'Xarid hisob-fakturalari'],
                'from' => ['id' => 777001, 'is_bot' => false, 'first_name' => 'Bekzod', 'last_name' => 'Taʼminot', 'language_code' => 'ru'],
                'date' => now()->timestamp,
            ], $message),
        ], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function photo(string $unique = 'AQAD-u1'): array
    {
        return ['photo' => [
            ['file_id' => 'small-'.$unique, 'file_unique_id' => 'small-'.$unique, 'file_size' => 1_200, 'width' => 90, 'height' => 120],
            ['file_id' => 'AgAC-'.$unique, 'file_unique_id' => $unique, 'file_size' => 120_000, 'width' => 1280, 'height' => 1706],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function groupReplies(): array
    {
        return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && (int) $request['chat_id'] === self::GROUP)
            ->map(fn (Request $request): array => $request->data())->values()->all();
    }

    public function test_a_photo_in_the_group_is_read_by_claude_and_approved_automatically(): void
    {
        $po = $this->receivedPo();
        $this->fakeApis();

        $this->sendToGroup(self::photo() + ['caption' => 'Texno, '.$po->number])->assertOk();

        $invoice = SupplierInvoice::query()->with(['files', 'items'])->sole();
        $this->assertSame(SupplierInvoiceSource::TelegramOcr, $invoice->source);
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->status);
        $this->assertTrue($invoice->auto_approved);
        $this->assertSame(SupplierInvoiceParseState::Parsed, $invoice->parse_state);
        $this->assertSame('100.00', $invoice->ocr_confidence);
        $this->assertSame($this->supplier->id, $invoice->company_id);
        $this->assertSame('302678901', $invoice->supplier_tax_id);
        $this->assertSame([$po->items[0]->id, $po->items[1]->id], $invoice->items->pluck('purchase_order_item_id')->all());
        $this->assertNull($invoice->edited_by);
        // Who posted it: the Telegram user, linked to the CRM user with that Telegram account (a preparer).
        $this->assertSame([777001, 'Bekzod Taʼminot', $this->purchaser->id], [$invoice->telegram_sender_id, $invoice->telegram_sender_name, $invoice->submitted_by]);
        $this->assertTrue($invoice->isPreparedBy($this->purchaser));
        // Only Telegram ids of the largest photo size.
        $file = $invoice->files->sole();
        $this->assertSame([self::GROUP, $this->updateId, 'AgAC-AQAD-u1', 'AQAD-u1', 'image/jpeg', 120_000], [$file->telegram_chat_id, $file->telegram_message_id, $file->telegram_file_id, $file->telegram_file_unique_id, $file->mime, $file->size]);
        $this->assertTrue($invoice->statusHistory()->where('event', DocumentHistoryEvent::Parsed->value)->exists());

        Http::assertSent(function (Request $request): bool {
            if (! str_starts_with($request->url(), 'https://api.anthropic.com/v1/messages')) {
                return false;
            }

            $this->assertSame([self::KEY], $request->header('x-api-key'));
            $this->assertSame('claude-sonnet-5-5', $request['model']);
            $this->assertSame('json_schema', $request['output_config']['format']['type']);
            $this->assertSame('default', $request['fallbacks']);
            $this->assertSame('image', $request['messages'][0]['content'][0]['type']);
            $this->assertSame('image/jpeg', $request['messages'][0]['content'][0]['source']['media_type']);
            $this->assertArrayNotHasKey('temperature', $request->data());

            return true;
        });

        // The reply in the group: number, supplier, outcome; never an amount or a bank detail.
        $reply = collect(self::groupReplies())->sole();
        $this->assertSame($this->updateId, $reply['reply_parameters']['message_id']);
        $this->assertStringContainsString($invoice->number, $reply['text']);
        $this->assertStringContainsString('Texno Distribyutsiya MChJ', $reply['text']);
        $this->assertStringContainsString('avtomatik tasdiqlandi', $reply['text']);
        foreach (['7 000 000', '7000000', '6 000 000', self::ACCOUNT, self::MFO] as $secret) {
            $this->assertStringNotContainsString($secret, $reply['text']);
        }

        // The key is never stored or logged; the request / response bodies aren't either.
        $logs = IntegrationLog::query()->get()->toJson().SupplierInvoice::query()->get()->toJson();
        $this->assertStringNotContainsString(self::KEY, $logs);
        $ocrLog = IntegrationLog::query()->where('operation', 'claude.read_invoice')->sole();
        $this->assertSame(['model' => 'claude-sonnet-5-5', 'pages' => 1], $ocrLog->request);
        $this->assertArrayNotHasKey('content', (array) $ocrLog->response);
        $this->assertArrayNotHasKey('messages', (array) $invoice->ocr_payload);
    }

    public function test_only_the_intake_group_is_taken(): void
    {
        $this->fakeApis();

        $this->sendToGroup(self::photo('other-group'), -1009999)->assertOk();
        $this->sendToGroup(['text' => 'Salom, hisob-faktura ertaga'])->assertOk();
        $this->sendToGroup(self::photo('from-bot') + ['from' => ['id' => 5, 'is_bot' => true, 'first_name' => 'Bot']])->assertOk();
        $this->sendToGroup(self::photo('private'), 777001, 'private')->assertOk();

        $this->assertSame(0, SupplierInvoice::query()->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api.anthropic.com'));
        $this->assertSame([], self::groupReplies());
    }

    public function test_without_a_configured_group_intake_is_off_and_admins_are_told_once(): void
    {
        config(['services.telegram.invoice_group_id' => null]);
        $this->fakeApis();

        $this->sendToGroup(self::photo('a'))->assertOk();
        $this->sendToGroup(self::photo('b'))->assertOk();

        $this->assertSame(0, SupplierInvoice::query()->count());
        $notices = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));
        $this->assertCount(1, $notices);
        $this->assertSame(777009, (int) $notices->first()['chat_id']);
        $this->assertStringContainsString((string) self::GROUP, $notices->first()['text']);
    }

    public function test_the_same_file_again_is_answered_as_a_duplicate(): void
    {
        $this->receivedPo();
        $this->fakeApis();

        $this->sendToGroup(self::photo('same'))->assertOk();
        $this->sendToGroup(self::photo('same'))->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $replies = self::groupReplies();
        $this->assertCount(2, $replies);
        $this->assertStringContainsString('allaqachon olingan: '.$invoice->number, $replies[1]['text']);

        // Rejected: the same file may come again as a new invoice.
        $invoice->forceFill(['status' => SupplierInvoiceStatus::Rejected])->save();
        $this->sendToGroup(self::photo('same'))->assertOk();
        $this->assertSame(2, SupplierInvoice::query()->count());
    }

    public function test_an_album_is_one_invoice_read_after_the_last_page(): void
    {
        Queue::fake();
        $this->fakeApis();

        $this->sendToGroup(self::photo('p1') + ['media_group_id' => 'album-1', 'caption' => 'PO-2026-12'])->assertOk();
        $this->sendToGroup(self::photo('p2') + ['media_group_id' => 'album-1'])->assertOk();

        $invoice = SupplierInvoice::query()->with('files')->sole();
        $this->assertSame('album-1', $invoice->telegram_media_group_id);
        $this->assertSame([1, 2], $invoice->files->pluck('page_no')->all());
        $this->assertSame(SupplierInvoiceParseState::Queued, $invoice->parse_state);
        Queue::assertPushed(ParseSupplierInvoice::class, fn (ParseSupplierInvoice $job): bool => $job->invoiceId === $invoice->id && $job->purchaseOrderHint === 'PO-2026-000012');

        // Too early: the job waits for more pages instead of reading.
        app()->call([new ParseSupplierInvoice($invoice->id), 'handle']);
        $this->assertSame(SupplierInvoiceParseState::Queued, $invoice->refresh()->parse_state);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api.anthropic.com'));

        $this->travel(10)->seconds();
        app()->call([new ParseSupplierInvoice($invoice->id), 'handle']);

        $this->assertSame(SupplierInvoiceParseState::Parsed, $invoice->refresh()->parse_state);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.anthropic.com') && count($request['messages'][0]['content']) === 3);
    }

    public function test_formats_sizes_and_the_hourly_limit(): void
    {
        Queue::fake();
        $this->fakeApis();

        $this->sendToGroup(['document' => ['file_id' => 'x1', 'file_unique_id' => 'x1', 'mime_type' => 'application/vnd.ms-excel', 'file_name' => 'schet.xls', 'file_size' => 9_000]])->assertOk();
        $this->sendToGroup(['document' => ['file_id' => 'x2', 'file_unique_id' => 'x2', 'mime_type' => 'application/pdf', 'file_name' => 'big.pdf', 'file_size' => 25 * 1024 * 1024]])->assertOk();
        $this->assertSame(0, SupplierInvoice::query()->count());

        $this->sendToGroup(['document' => ['file_id' => 'x3', 'file_unique_id' => 'x3', 'mime_type' => 'application/pdf', 'file_name' => 'schet-1452.pdf', 'file_size' => 90_000]])->assertOk();
        $this->assertSame(['application/pdf', 'schet-1452.pdf'], [SupplierInvoice::query()->sole()->files()->sole()->mime, SupplierInvoice::query()->sole()->files()->sole()->original_name]);

        for ($i = 0; $i < 31; $i++) {
            $this->sendToGroup(self::photo("bulk-{$i}"))->assertOk();
        }

        // 30 files per sender per hour (the PDF above was the first), then one "later" reply.
        $this->assertSame(30, SupplierInvoice::query()->count());
        $texts = array_column(self::groupReplies(), 'text');
        $this->assertStringContainsString('JPG, PNG yoki PDF', $texts[0]);
        $this->assertStringContainsString('20 MB', $texts[1]);
        $this->assertCount(1, array_filter($texts, fn (string $text): bool => str_contains($text, '30 tadan ortiq')));
    }

    public function test_not_an_invoice_waits_for_a_person(): void
    {
        $this->fakeApis($this->reading(['is_invoice' => false]));

        $this->sendToGroup(self::photo())->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame(SupplierInvoiceParseState::NotInvoice, $invoice->parse_state);
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertContains('not_invoice', array_column($invoice->review_reasons, 'code'));
        $this->assertSame(0, $invoice->items()->count());
        $this->assertStringContainsString('hisob-faktura emas', self::groupReplies()[0]['text']);
    }

    public function test_unsure_values_stop_the_automatic_approval(): void
    {
        $this->receivedPo();
        $this->fakeApis($this->reading(['unsure' => ['invoice.number', 'lines.2.qty']]));

        $this->sendToGroup(self::photo())->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertSame([['code' => 'unsure_read', 'fields' => 'invoice.number, lines.2.qty']], $invoice->review_reasons);
        $this->assertStringContainsString('tekshirish kerak', self::groupReplies()[0]['text']);

        // A person confirms it (nothing blocks), finance approves.
        $this->invoices()->confirmMatch($invoice, $this->purchaser);
        $this->assertSame(SupplierInvoiceStatus::Approved, $this->invoices()->approve($invoice->refresh(), $this->finance)->status);
    }

    public function test_confidence_is_the_share_of_our_checks_and_the_supplier_comes_from_the_stir_only(): void
    {
        $reading = $this->reading(['supplier' => ['tax_id' => '12345', 'name' => 'Texno Distribyutsiya MChJ'], 'invoice' => ['total' => 7_500_000]]);
        $reading['lines'][0]['unit_price'] = 2_500_000;
        $this->fakeApis($reading);

        $this->sendToGroup(self::photo())->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertNull($invoice->company_id);
        $checks = $invoice->ocr_payload['checks'];
        $this->assertFalse($checks['tax_id']);
        $this->assertFalse($checks['supplier_known']);
        $this->assertFalse($checks['lines_total']);
        $this->assertFalse($checks['lines.1.amount']);
        $this->assertTrue($checks['lines.2.amount']);
        $this->assertSame(round(count(array_filter($checks)) / count($checks) * 100, 2), (float) $invoice->ocr_confidence);
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertContains('unknown_supplier', array_column($invoice->review_reasons, 'code'));
        $this->assertStringContainsString('Texno Distribyutsiya MChJ', self::groupReplies()[0]['text']);
    }

    public function test_lines_that_cant_be_stored_are_left_out_and_flagged(): void
    {
        $this->receivedPo();
        $reading = $this->reading(['invoice' => ['currency' => "so'm"]]);
        $reading['lines'][] = ['text' => 'Kabel', 'sku' => null, 'barcode' => null, 'qty' => 1.5, 'unit' => 'dona', 'unit_price' => 1000, 'line_total' => 1500, 'vat_rate' => 12, 'vat_amount' => null, 'kind' => 'goods'];
        $reading['lines'][] = ['text' => null, 'sku' => null, 'barcode' => null, 'qty' => null, 'unit' => null, 'unit_price' => null, 'line_total' => null, 'vat_rate' => null, 'vat_amount' => null, 'kind' => 'goods'];
        $this->fakeApis($reading);

        $this->sendToGroup(self::photo())->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame('UZS', $invoice->currency);
        $this->assertSame(2, $invoice->items()->count());
        $this->assertSame([3, 4], $invoice->ocr_payload['left_out_lines']);
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertContains('unsure_read', array_column($invoice->review_reasons, 'code'));
    }

    public function test_a_foreign_currency_is_kept_and_never_automatic(): void
    {
        $this->receivedPo();
        $this->fakeApis($this->reading(['invoice' => ['currency' => '$']]));

        $this->sendToGroup(self::photo())->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame('USD', $invoice->currency);
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertContains('foreign_currency', array_column($invoice->review_reasons, 'code'));
    }

    public function test_reader_failures_leave_it_unreadable_for_a_person(): void
    {
        $cases = [
            'not_configured' => [fn () => config(['services.anthropic.api_key' => null]), self::claudeReply($this->reading())],
            'http_400' => [null, Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad']], 400)],
            'refused' => [null, self::claudeReply([], 'refusal')],
            'too_long' => [null, self::claudeReply([], 'max_tokens')],
            'invalid_reply' => [null, self::claudeReply(['is_invoice' => 'yes'])],
        ];

        foreach ($cases as $reason => [$before, $response]) {
            config(['services.anthropic.api_key' => self::KEY]);
            $before && $before();
            $this->resetHttp();
            $this->fakeApis(fn () => $response);

            $this->sendToGroup(self::photo("fail-{$reason}"))->assertOk();

            $invoice = SupplierInvoice::query()->latest('created_at')->latest('id')->first();
            $this->assertSame(SupplierInvoiceParseState::Failed, $invoice->parse_state, $reason);
            $this->assertSame($reason, $invoice->parse_error);
            $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
            $this->assertContains('parse_failed', array_column($invoice->review_reasons, 'code'));
            $this->assertStringContainsString('oʻqib boʻlmadi', collect(self::groupReplies())->last()['text']);
        }
    }

    public function test_network_and_overload_errors_are_retried_and_the_key_is_redacted(): void
    {
        Queue::fake();
        $this->fakeApis(fn () => Http::failedConnection('cURL error 28 while sending x-api-key: '.self::KEY));
        $this->sendToGroup(self::photo())->assertOk();
        $invoice = SupplierInvoice::query()->sole();

        try {
            app()->call([new ParseSupplierInvoice($invoice->id), 'handle']);
            $this->fail('A connection error is retried.');
        } catch (InvoiceParserException $exception) {
            $this->assertTrue($exception->retryable);
            $this->assertStringNotContainsString(self::KEY, $exception->getMessage());
        }

        $this->assertSame(SupplierInvoiceParseState::Queued, $invoice->refresh()->parse_state);
        $this->assertStringNotContainsString(self::KEY, IntegrationLog::query()->get()->toJson());
        $this->assertStringContainsString('***', (string) IntegrationLog::query()->where('operation', 'claude.read_invoice')->value('error'));

        $this->resetHttp();
        $this->fakeApis(fn () => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error']], 529));

        try {
            app(InvoiceParser::class)->parse([['mime' => 'image/jpeg', 'data' => 'x']]);
            $this->fail('Overloaded is retried.');
        } catch (InvoiceParserException $exception) {
            $this->assertSame(['http_529', true], [$exception->reason, $exception->retryable]);
        }

        // The worker gives up after the last try: unreadable, for a person.
        (new ParseSupplierInvoice($invoice->id))->failed(new \RuntimeException('timeout'));
        $this->assertSame(SupplierInvoiceParseState::Failed, $invoice->refresh()->parse_state);
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
    }

    public function test_read_again_is_admin_only_for_open_invoices_and_has_a_command(): void
    {
        Queue::fake();
        $this->fakeApis();
        $this->sendToGroup(self::photo())->assertOk();
        $invoice = SupplierInvoice::query()->sole();
        $workflow = app(SupplierInvoiceWorkflow::class);

        // Still waiting to be read: nothing to ask for.
        $this->assertRefusedWith(fn () => $workflow->requestReparse($invoice, $this->admin), __('supplier_invoices.errors.already_reading'));

        $workflow->markParseFailed($invoice, 'not_configured');
        Queue::fake();

        foreach ([$this->purchaser, $this->finance, $this->operator] as $user) {
            try {
                $workflow->requestReparse($invoice->refresh(), $user);
                $this->fail("{$user->name} may not ask to read it again.");
            } catch (AuthorizationException) {
                $this->assertSame(SupplierInvoiceParseState::Failed, $invoice->refresh()->parse_state);
            }
        }

        $workflow->requestReparse($invoice->refresh(), $this->admin);
        $this->assertSame(SupplierInvoiceParseState::Queued, $invoice->refresh()->parse_state);
        $this->assertTrue($invoice->statusHistory()->where('event', DocumentHistoryEvent::ReparseRequested->value)->where('user_id', $this->admin->id)->exists());
        Queue::assertPushed(ParseSupplierInvoice::class, fn (ParseSupplierInvoice $job): bool => $job->invoiceId === $invoice->id && $job->reply === false);

        $invoice->forceFill(['parse_state' => SupplierInvoiceParseState::Parsed])->save();
        $this->artisan('supplier-invoices:reparse', ['invoice' => $invoice->number])->assertSuccessful();
        $this->assertSame(SupplierInvoiceParseState::Queued, $invoice->refresh()->parse_state);

        $invoice->forceFill(['status' => SupplierInvoiceStatus::Approved, 'parse_state' => SupplierInvoiceParseState::Parsed])->save();
        $this->artisan('supplier-invoices:reparse', ['invoice' => $invoice->id])->assertFailed();
        $this->artisan('supplier-invoices:reparse', ['invoice' => 'SINV-2026-999999'])->assertFailed();
        $this->assertFalse($this->admin->can('reparse', $invoice));
    }

    public function test_a_re_read_replaces_the_values_but_keeps_a_hand_edit_from_automatic_approval(): void
    {
        $this->receivedPo();
        $this->fakeApis($this->reading(['unsure' => ['invoice.number']]));
        $this->sendToGroup(self::photo())->assertOk();
        $invoice = SupplierInvoice::query()->sole();
        $this->invoices()->update($invoice, $this->purchaser, ['supplier_number' => '1452-A']);

        $this->resetHttp();
        $this->fakeApis();
        app(SupplierInvoiceWorkflow::class)->requestReparse($invoice->refresh(), $this->admin);

        $invoice->refresh();
        $this->assertSame('1452', $invoice->supplier_number);
        $this->assertSame(SupplierInvoiceParseState::Parsed, $invoice->parse_state);
        // Edited by a person once: finance approves it (no automatic approval), and the group isn't told again.
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame(['edited_by_person'], array_column($invoice->review_reasons, 'code'));
        $this->assertSame([], self::groupReplies());
    }

    public function test_an_anonymous_group_admin_is_taken_as_the_group(): void
    {
        Queue::fake();
        $this->fakeApis();

        $this->sendToGroup(self::photo('anon') + [
            'from' => ['id' => 1087968824, 'is_bot' => true, 'first_name' => 'Group', 'username' => 'GroupAnonymousBot'],
            'sender_chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'Xarid hisob-fakturalari'],
        ])->assertOk();
        // A channel posting into the group (another sender_chat) is still a bot sender: ignored.
        $this->sendToGroup(self::photo('channel') + [
            'from' => ['id' => 136817688, 'is_bot' => true, 'first_name' => 'Channel', 'username' => 'Channel_Bot'],
            'sender_chat' => ['id' => -1003000000009, 'type' => 'channel', 'title' => 'News'],
        ])->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame([null, 'Guruh admini', null], [$invoice->telegram_sender_id, $invoice->telegram_sender_name, $invoice->submitted_by]);
        $this->assertSame([], $invoice->preparers());
    }

    public function test_nothing_approves_an_invoice_while_it_is_being_read(): void
    {
        $this->receivedPo();
        $this->fakeApis($this->reading(['unsure' => ['invoice.number']]));
        $this->sendToGroup(self::photo())->assertOk();
        $invoice = SupplierInvoice::query()->sole();

        Queue::fake();
        app(SupplierInvoiceWorkflow::class)->requestReparse($invoice->refresh(), $this->admin);
        $this->assertContains('being_read', array_column($invoice->refresh()->review_reasons, 'code'));

        // Not automatically, and not by a person.
        $this->assertContains('being_read', array_column($this->invoices()->evaluate($invoice), 'code'));
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->refresh()->status);
        $this->assertRefusedWith(fn () => $this->invoices()->confirmMatch($invoice, $this->purchaser), __('supplier_invoices.checks.being_read'));

        // Cleared once the new reading is written.
        $this->resetHttp();
        $this->fakeApis();
        app()->call([new ParseSupplierInvoice($invoice->id, null, false), 'handle']);
        $this->assertNotContains('being_read', array_column((array) $invoice->refresh()->review_reasons, 'code'));
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->status);
    }

    public function test_the_checks_use_the_locked_row_even_when_the_callers_model_is_stale(): void
    {
        // Part A leftover: nothing is read before the locks; a supplier set since the caller loaded the invoice is
        // found on the locked row and its POs are locked and matched as well.
        $po = $this->receivedPo();
        $invoice = $this->fromBot([['ZD421', 2, 6_000_000], ['ML-58', 100, 1_000_000]], ['company_id' => null]);
        $stale = SupplierInvoice::query()->find($invoice->id);
        SupplierInvoice::query()->whereKey($invoice->id)->update(['company_id' => $this->supplier->id]);

        $this->assertNull($stale->company_id);
        $this->assertSame([], $this->invoices()->evaluate($stale));
        $this->assertSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
        $this->assertSame($po->id, $invoice->purchase_order_id);
    }

    /**
     * Http::fake() adds stubs to the ones already there (the first match wins): start over with a fresh client.
     */
    private function resetHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function assertRefusedWith(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Expected TransitionNotAllowed: '.$message);
        } catch (TransitionNotAllowed $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
