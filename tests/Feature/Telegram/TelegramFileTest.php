<?php

namespace Tests\Feature\Telegram;

use App\Models\TelegramMessage;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * On-demand Telegram files: resolved with getFile and streamed, never stored.
 */
class TelegramFileTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'file-test-token';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['services.telegram.bot_token' => self::TOKEN]);
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function fakeTelegramFile(string $body = '%PDF-1.4 test'): void
    {
        Http::fake([
            'api.telegram.org/bot*/getFile' => Http::response(['ok' => true, 'result' => ['file_id' => 'x', 'file_path' => 'documents/file_1.pdf', 'file_size' => strlen($body)]]),
            'api.telegram.org/file/bot*' => Http::response($body),
        ]);
    }

    public function test_a_permitted_user_downloads_the_file_through_the_crm(): void
    {
        $this->fakeTelegramFile();
        $message = TelegramMessage::factory()->document('Schyot 12.pdf')->create();

        $response = $this->actingAs($this->staff('sales-manager'))->get(route('crm.telegram.files.show', $message));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertSame('%PDF-1.4 test', $response->streamedContent());
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/getFile') && $request['file_id'] === $message->file_id);
    }

    public function test_roles_without_the_permission_are_refused(): void
    {
        Http::fake();
        $message = TelegramMessage::factory()->document()->create();

        $this->actingAs($this->staff('operator'))->get(route('crm.telegram.files.show', $message))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_guests_are_sent_to_the_login(): void
    {
        $message = TelegramMessage::factory()->document()->create();

        $this->get(route('crm.telegram.files.show', $message))->assertRedirect(route('crm.login'));
    }

    public function test_a_message_without_a_file_is_not_found(): void
    {
        Http::fake();
        $message = TelegramMessage::factory()->create();

        $this->actingAs($this->staff('admin'))->get(route('crm.telegram.files.show', $message))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_file_over_the_bot_api_limit_is_reported_as_too_big(): void
    {
        Http::fake(['api.telegram.org/bot*/getFile' => Http::response(['ok' => false, 'description' => 'Bad Request: file is too big'], 400)]);
        $message = TelegramMessage::factory()->document()->create();

        $this->actingAs($this->staff('admin'))->get(route('crm.telegram.files.show', $message))->assertStatus(413);
    }

    public function test_a_file_telegram_no_longer_has_is_reported_as_gone(): void
    {
        Http::fake(['api.telegram.org/bot*/getFile' => Http::response(['ok' => false, 'description' => 'Bad Request: wrong file_id or the file is temporarily unavailable'], 400)]);
        $message = TelegramMessage::factory()->document()->create();

        $this->actingAs($this->staff('admin'))->get(route('crm.telegram.files.show', $message))->assertStatus(410);
    }

    public function test_the_status_check_answers_the_download_url_and_the_download_reuses_the_resolved_path(): void
    {
        $this->fakeTelegramFile();
        $message = TelegramMessage::factory()->document()->create();
        $admin = $this->staff('admin');

        $this->actingAs($admin)->getJson(route('crm.telegram.files.status', $message))
            ->assertOk()
            ->assertJson(['ok' => true, 'url' => route('crm.telegram.files.show', $message)]);

        $this->actingAs($admin)->get(route('crm.telegram.files.show', $message))->assertOk();

        Http::assertSentCount(2);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/getFile')));
    }

    public function test_the_status_check_reports_gone_too_big_and_unreachable_as_json_for_the_attachment(): void
    {
        $message = TelegramMessage::factory()->document()->create();
        $admin = $this->staff('admin');

        Http::fake(['api.telegram.org/bot*/getFile' => Http::sequence()
            ->push(['ok' => false, 'description' => 'Bad Request: wrong file_id or the file is temporarily unavailable'], 400)
            ->push(['ok' => false, 'description' => 'Bad Request: file is too big'], 400)
            ->pushFailedConnection()]);

        $this->actingAs($admin)->getJson(route('crm.telegram.files.status', $message))
            ->assertStatus(410)
            ->assertJson(['ok' => false, 'reason' => 'unavailable', 'message' => __('telegram.crm.conversations.file_gone')]);

        $this->actingAs($admin)->getJson(route('crm.telegram.files.status', $message))->assertStatus(413)->assertJsonPath('reason', 'too_big');

        $this->actingAs($admin)->getJson(route('crm.telegram.files.status', $message))
            ->assertStatus(502)
            ->assertJsonPath('message', __('telegram.crm.conversations.file_unreachable'));
    }

    public function test_a_file_stored_as_over_20_mb_is_refused_without_asking_telegram(): void
    {
        Http::fake();
        $message = TelegramMessage::factory()->document('video.mp4', 'video/mp4', 30 * 1024 * 1024)->create();

        $this->actingAs($this->staff('admin'))->getJson(route('crm.telegram.files.status', $message))->assertStatus(413);
        Http::assertNothingSent();
    }

    public function test_the_status_check_needs_the_permission(): void
    {
        Http::fake();
        $message = TelegramMessage::factory()->document()->create();

        $this->actingAs($this->staff('operator'))->getJson(route('crm.telegram.files.status', $message))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_downloads_are_rate_limited_per_user(): void
    {
        $this->fakeTelegramFile();
        $message = TelegramMessage::factory()->document()->create();
        $admin = $this->staff('admin');

        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->actingAs($admin)->get(route('crm.telegram.files.show', $message))->assertOk();
        }

        $this->actingAs($admin)->get(route('crm.telegram.files.show', $message))->assertTooManyRequests();
    }
}
