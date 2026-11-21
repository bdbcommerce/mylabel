<?php

namespace Tests\Feature\SupplierInvoices;

use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceStatus;
use App\Jobs\NotifyAdminsOfGoodsReceiptApproval;
use App\Jobs\NotifyAdminsOfPurchaseOrderApproval;
use App\Jobs\NotifyGoodsReceiptDecision;
use App\Jobs\NotifyPurchaseOrderDecision;
use App\Jobs\ParseSupplierInvoice;
use App\Jobs\PushGoodsReceiptToOneC;
use App\Jobs\PushPurchaseOrderToOneC;
use App\Jobs\PushSupplierInvoiceToOneC;
use App\Models\Company;
use App\Models\IntegrationLog;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Documents\SupplierInvoiceWorkflow;
use App\Services\Documents\SupplierProductAliases;
use App\Services\Telegram\UpdateHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * QA (S13 Part B): private chats unchanged while intake is on, ignored update kinds, PDF page limit, secrets kept out of
 * job payloads / logs / stored rows, supplier by STIR only, group replies without money or bank data.
 */
class SupplierInvoiceIntakeQaTest extends TestCase
{
    use RefreshDatabase, SupplierInvoiceFixtures;

    private const GROUP = -1002000000001;

    private const KEY = 'sk-ant-qa-secret-987';

    private const SECRET = 'webhook-secret';

    private int $updateId = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierInvoices();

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
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reading(array $override = []): array
    {
        return array_replace_recursive([
            'is_invoice' => true,
            'supplier' => ['name' => 'Texno Distribyutsiya MChJ', 'tax_id' => '302678901', 'bank_account' => '20208000900999999001', 'bank_mfo' => '00999'],
            'invoice' => ['number' => '77', 'date' => today()->format('Y-m-d'), 'currency' => 'UZS', 'total' => 6_000_000, 'vat_total' => null, 'purchase_order_reference' => null],
            'lines' => [['text' => 'Printer Zebra ZD421', 'sku' => 'ZD421', 'barcode' => null, 'qty' => 2, 'unit' => 'dona', 'unit_price' => 3_000_000, 'line_total' => 6_000_000, 'vat_rate' => 12, 'vat_amount' => null, 'kind' => 'goods']],
            'unsure' => [],
        ], $override);
    }

    private function fakeApis(mixed $claude = null, string $file = 'fake-bytes'): void
    {
        Http::fake([
            'api.telegram.org/file/*' => Http::response($file),
            'api.telegram.org/*/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/f.pdf']]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            'api.anthropic.com/*' => $claude ?? Http::response([
                'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn',
                'content' => [['type' => 'text', 'text' => json_encode($this->reading())]],
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function update(array $update): TestResponse
    {
        return $this->postJson(route('telegram.webhook'), ['update_id' => ++$this->updateId] + $update, ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET]);
    }

    /**
     * @return array<string, mixed>
     */
    private function groupMessage(array $extra): array
    {
        return array_merge([
            'message_id' => ++$this->updateId,
            'chat' => ['id' => self::GROUP, 'type' => 'supergroup', 'title' => 'Xarid'],
            'from' => ['id' => 777001, 'is_bot' => false, 'first_name' => 'Bekzod'],
            'date' => now()->timestamp,
        ], $extra);
    }

    private static function pdf(string $unique): array
    {
        return ['document' => ['file_id' => 'doc-'.$unique, 'file_unique_id' => $unique, 'mime_type' => 'application/pdf', 'file_name' => 'schet.pdf', 'file_size' => 50_000]];
    }

    private function anthropicCalls(): int
    {
        return collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'api.anthropic.com'))->count();
    }

    public function test_private_staff_linking_still_works_while_the_intake_group_is_on(): void
    {
        $this->fakeApis();
        $user = User::factory()->create();
        $user->assignRole('operator');
        $token = str(UpdateHandler::linkUrlFor($user))->after('?start=')->toString();

        $this->update(['message' => ['message_id' => 1, 'chat' => ['id' => 555777, 'type' => 'private'], 'from' => ['id' => 555777, 'language_code' => 'en'], 'text' => '/start '.$token]])->assertOk();
        $this->update(['message' => ['message_id' => 2, 'chat' => ['id' => 555777, 'type' => 'private'], 'from' => ['id' => 555777], 'contact' => ['phone_number' => '+998901112233', 'user_id' => 555777]]])->assertOk();

        $this->assertSame(555777, (int) $user->refresh()->telegram_chat_id);
        // A photo in the private chat is not an intake either.
        $this->update(['message' => ['message_id' => 3, 'chat' => ['id' => 555777, 'type' => 'private'], 'from' => ['id' => 555777], 'photo' => [['file_id' => 'p', 'file_unique_id' => 'p', 'file_size' => 10]]]])->assertOk();
        $this->assertSame(0, SupplierInvoice::query()->count());
        $this->assertSame(0, $this->anthropicCalls());
    }

    public function test_edited_messages_channel_posts_and_a_start_command_in_the_group_are_ignored(): void
    {
        $this->fakeApis();

        $this->update(['edited_message' => $this->groupMessage(self::pdf('ed-1'))])->assertOk();
        $this->update(['channel_post' => $this->groupMessage(self::pdf('ch-1'))])->assertOk();
        $this->update(['message' => $this->groupMessage(['text' => '/start abc'])])->assertOk();

        $this->assertSame(0, SupplierInvoice::query()->count());
        $this->assertSame([], collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->all());
    }

    public function test_a_pdf_goes_as_a_document_block_and_one_over_ten_pages_is_not_sent_to_claude(): void
    {
        $this->receivedPo();
        $this->fakeApis(null, '%PDF-1.4 /Type /Page /Type /Pages');
        $this->update(['message' => $this->groupMessage(self::pdf('pdf-ok'))])->assertOk();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.anthropic.com')
            && $request['messages'][0]['content'][0]['type'] === 'document'
            && $request['messages'][0]['content'][0]['source']['media_type'] === 'application/pdf'
            && $request['messages'][0]['content'][0]['source']['type'] === 'base64');
        $this->assertSame(1, $this->anthropicCalls());

        Http::swap(new Factory);
        Http::preventStrayRequests();
        $this->fakeApis(null, '%PDF-1.4 '.str_repeat('/Type /Page ', 11));
        $this->update(['message' => $this->groupMessage(self::pdf('pdf-11'))])->assertOk();

        $invoice = SupplierInvoice::query()->whereHas('files', fn ($q) => $q->where('telegram_file_unique_id', 'pdf-11'))->sole();
        $this->assertSame([SupplierInvoiceParseState::Failed, 'too_many_pages'], [$invoice->parse_state, $invoice->parse_error]);
        $this->assertSame(0, $this->anthropicCalls());
    }

    public function test_the_key_is_not_in_the_job_payload_logs_rows_or_errors_even_when_the_api_echoes_it(): void
    {
        Queue::fake();
        $this->fakeApis(Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key '.self::KEY]], 401));
        $this->update(['message' => $this->groupMessage(self::pdf('key-1'))])->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        Queue::assertPushed(ParseSupplierInvoice::class, function (ParseSupplierInvoice $job): bool {
            $this->assertStringNotContainsString(self::KEY, serialize($job));
            $this->assertStringNotContainsString('fake-bytes', serialize($job));

            return true;
        });

        app()->call([new ParseSupplierInvoice($invoice->id), 'handle']);

        $invoice->refresh();
        $this->assertSame([SupplierInvoiceParseState::Failed, 'http_401'], [$invoice->parse_state, $invoice->parse_error]);
        $dump = IntegrationLog::query()->get()->toJson().SupplierInvoice::query()->get()->toJson()
            .json_encode($invoice->statusHistory()->get()).(is_file(storage_path('logs/laravel.log')) ? file_get_contents(storage_path('logs/laravel.log')) : '');
        $this->assertStringNotContainsString(self::KEY, $dump);
        $this->assertSame('http_401: authentication_error', IntegrationLog::query()->where('operation', 'claude.read_invoice')->value('error'));
    }

    public function test_the_supplier_comes_only_from_a_unique_supplier_stir(): void
    {
        // A second supplier with the same STIR: not identified, even though the name matches exactly.
        $twin = Company::factory()->create(['tax_id' => '302678901', 'is_supplier' => true, 'is_client' => false]);
        $this->fakeApis();
        $this->update(['message' => $this->groupMessage(self::pdf('stir-1'))])->assertOk();
        $this->assertNull(SupplierInvoice::query()->sole()->company_id);

        // A client-only company with the read STIR isn't taken either.
        $twin->forceDelete();
        $this->supplier->forceFill(['is_supplier' => false, 'is_client' => true])->save();
        $this->update(['message' => $this->groupMessage(self::pdf('stir-2'))])->assertOk();
        $this->assertNull(SupplierInvoice::query()->whereHas('files', fn ($q) => $q->where('telegram_file_unique_id', 'stir-2'))->sole()->company_id);
    }

    public function test_the_group_reply_never_carries_amounts_or_bank_data_and_escapes_the_read_name(): void
    {
        $this->receivedPo();
        $this->fakeApis(Http::response(['model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(
            $this->reading(['supplier' => ['tax_id' => '999999999', 'name' => '<a href="x">Evil</a> MChJ']]),
        )]]]));

        $this->update(['message' => $this->groupMessage(self::pdf('reply-1'))])->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $reply = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && (int) $request['chat_id'] === self::GROUP)->sole();
        foreach (['6 000 000', '6000000', '3 000 000', '20208000900999999001', '00999', '999999999', '<a href'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $reply['text']);
        }
        $this->assertStringContainsString('&lt;a href', $reply['text']);
        $this->assertStringContainsString($invoice->number, $reply['text']);
    }

    public function test_an_invoice_queued_to_be_read_again_is_not_approved_automatically_on_its_old_values(): void
    {
        $this->receivedPo();
        $line = fn (?string $sku, string $text, float $qty, float $price): array => [
            'text' => $text, 'sku' => $sku, 'barcode' => null, 'qty' => $qty, 'unit' => 'dona', 'unit_price' => $price,
            'line_total' => $qty * $price, 'vat_rate' => 12, 'vat_amount' => round($qty * $price * 12 / 112), 'kind' => 'goods',
        ];
        $reading = $this->reading([
            'supplier' => ['bank_account' => self::ACCOUNT, 'bank_mfo' => self::MFO],
            'invoice' => ['total' => 7_000_000, 'vat_total' => 750_000],
            'unsure' => ['invoice.number'],
        ]);
        $reading['lines'] = [$line(null, 'Termoprinter Z-421 USB', 2, 3_000_000), $line('ML-58', 'Termoetiketka 58x40', 100, 10_000)];
        $this->fakeApis(Http::response(['model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($reading)]]]));
        $this->update(['message' => $this->groupMessage(self::pdf('rr-1'))])->assertOk();

        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame(SupplierInvoiceStatus::NeedsReview, $invoice->status);
        $this->assertContains('unsure_read', array_column($invoice->review_reasons, 'code'));

        // An admin asks to read it again; the job hasn't run yet when the purchase manager links the unlinked line.
        Queue::fake();
        app(SupplierInvoiceWorkflow::class)->requestReparse($invoice->refresh(), $this->admin);
        $this->assertSame(SupplierInvoiceParseState::Queued, $invoice->refresh()->parse_state);
        $unlinked = $invoice->items()->whereNull('product_id')->firstOrFail();
        app(SupplierProductAliases::class)->linkLine($this->purchaser, $unlinked, $this->printer);

        // The values the reader marked unsure are still the ones on the invoice: it must not be approved (and sent to 1C).
        $this->assertNotSame(SupplierInvoiceStatus::Approved, $invoice->refresh()->status);
    }
}
