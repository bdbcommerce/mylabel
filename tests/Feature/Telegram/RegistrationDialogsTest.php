<?php

namespace Tests\Feature\Telegram;

use App\Enums\ContactStatus;
use App\Enums\RegistrationRejectReason;
use App\Enums\RegistrationStatus;
use App\Jobs\NotifyRegistrationReviewed;
use App\Livewire\Crm\Registrations\Index;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\User;
use App\Services\Registrations\RegistrationNotice;
use App\Services\Registrations\RegistrationReview;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Reject reasons with the person's message, the "I checked" tick for unconfirmed STIRs, message previews, and the
 * live "decided by someone else" state (telegram-intake mockup screen 3).
 */
class RegistrationDialogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role = 'admin'): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function pending(string $locale = 'ru', ?string $stirStatus = null): CompanyRegistration
    {
        $user = User::factory()->create(['name' => 'Ирина Ким', 'email' => null]);
        $user->forceFill(['locale' => $locale, 'telegram_chat_id' => 610000777])->save();
        $factory = CompanyRegistration::factory();
        $registration = ($stirStatus !== null ? $factory->unverified($stirStatus) : $factory)->create(['user_id' => $user->id, 'full_name' => 'Ирина Ким']);
        CompanyUser::create(['company_id' => $registration->company_id, 'user_id' => $user->id, 'status' => ContactStatus::Pending]);

        return $registration;
    }

    public function test_the_reject_dialog_offers_the_reasons_prefilled_in_the_persons_language_with_a_preview(): void
    {
        $registration = $this->pending('ru');

        $html = Livewire::actingAs($this->staff())->test(Index::class)->call('openRegistration', $registration->id)->html();
        $reject = collect($this->dialogs($html))->firstWhere('tone', 'danger');

        $select = $reject['selects'][0];
        $this->assertTrue($select['fillsReason']);
        $this->assertSame(array_map(fn (RegistrationRejectReason $reason) => $reason->label(), RegistrationRejectReason::cases()), array_column($select['options'], 'label'));
        $this->assertSame(__('telegram.registration_rejection.not_business', [], 'ru'), collect($select['options'])->firstWhere('value', 'not_business')['fill']);
        $this->assertSame('', collect($select['options'])->firstWhere('value', 'other')['fill']);
        $this->assertSame(__('telegram.registration_rejection.verify', [], 'ru'), $reject['reasonValue']);
        $this->assertSame('required', $reject['reason']);
        $this->assertTrue($reject['preview']['fromReason']);
    }

    /**
     * The confirm dialog configs on a page (Js::from renders them as JSON.parse('…')).
     *
     * @return list<array<string, mixed>>
     */
    private function dialogs(string $html): array
    {
        preg_match_all("/JSON\.parse\('(.*?)'\)/s", html_entity_decode($html), $matches);

        return array_values(array_filter(array_map(fn (string $encoded) => json_decode((string) json_decode('"'.$encoded.'"'), true), $matches[1]), 'is_array'));
    }

    public function test_rejecting_stores_the_reason_code_and_sends_the_message_as_written(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $registration = $this->pending('ru');

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('reject', $registration->id, 'not_business', 'Мы работаем только с организациями. <Пишите нам>')
            ->assertReturned(null);

        $registration->refresh();
        $this->assertSame(RegistrationStatus::Rejected, $registration->status);
        $this->assertSame(RegistrationRejectReason::NotBusiness, $registration->rejection_reason_code);
        $this->assertSame('Мы работаем только с организациями. <Пишите нам>', $registration->rejection_reason);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['text'] === 'Мы работаем только с организациями. &lt;Пишите нам&gt;');
        $this->assertSame('Мы работаем только с организациями. <Пишите нам>', RegistrationNotice::plain(RegistrationNotice::rejectedHtml($registration)));
    }

    public function test_reject_needs_a_known_reason_and_a_message(): void
    {
        Queue::fake();
        $registration = $this->pending();
        $component = Livewire::actingAs($this->staff())->test(Index::class);

        $component->call('reject', $registration->id, 'other', '  ')->assertReturned(fn (?string $error): bool => filled($error));
        $component->call('reject', $registration->id, 'because', 'Matn')->assertReturned(fn (?string $error): bool => filled($error));

        $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_approving_an_unconfirmed_stir_needs_the_tick_and_records_who_ticked(): void
    {
        Queue::fake();
        foreach (['not_found', 'failed', 'not_configured', 'not_checked'] as $index => $status) {
            $registration = $this->pending(stirStatus: $status);
            $registration->user->forceFill(['telegram_chat_id' => 610000800 + $index])->save();
            $reviewer = $this->staff('sales-manager');

            Livewire::actingAs($reviewer)->test(Index::class)
                ->call('openRegistration', $registration->id)
                ->assertSee(__('crm.registrations.stir_tick'))
                ->call('approve', $registration->id)
                ->assertReturned(__('crm.registrations.errors.stir_unverified'));
            $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status, $status);

            Livewire::actingAs($reviewer)->test(Index::class)->call('approve', $registration->id, null, null, [], true)->assertReturned(null);

            $registration->refresh();
            $this->assertSame(RegistrationStatus::Approved, $registration->status, $status);
            $this->assertSame($reviewer->id, $registration->stir_confirmed_by);
            $this->assertNotNull($registration->stir_confirmed_at);
        }
    }

    public function test_a_registry_match_needs_no_tick(): void
    {
        Queue::fake();
        $registration = $this->pending();

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertDontSee(__('crm.registrations.stir_tick'))
            ->call('approve', $registration->id)
            ->assertReturned(null);

        $this->assertNull($registration->refresh()->stir_confirmed_by);
        Queue::assertPushed(NotifyRegistrationReviewed::class);
    }

    public function test_the_approve_dialog_previews_the_message_in_the_persons_language(): void
    {
        $registration = $this->pending('ru');
        $expected = RegistrationNotice::plain(RegistrationNotice::approvedHtml($registration));

        $this->assertStringContainsString('Ирина Ким', $expected);
        $this->assertStringNotContainsString('<b>', $expected);

        $html = Livewire::actingAs($this->staff())->test(Index::class)->call('openRegistration', $registration->id)->html();
        $approve = collect($this->dialogs($html))->first(fn (array $dialog) => ($dialog['tone'] ?? null) !== 'danger');

        $this->assertSame($expected, $approve['preview']['text']);
        $this->assertSame(__('telegram.assistant.open_mini_app_button', [], 'ru'), $approve['preview']['button']);
        $this->assertNull($approve['tick']);
    }

    public function test_a_decision_by_someone_else_shows_on_the_next_refresh_with_the_commands_disabled(): void
    {
        Queue::fake();
        $registration = $this->pending();
        $colleague = $this->staff('sales-manager');

        $component = Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertDontSee('data-decided-meanwhile', false);

        app(RegistrationReview::class)->approve($registration, $colleague);

        $component->call('$refresh')
            ->assertSee('data-decided-meanwhile', false)
            ->assertSee($colleague->name)
            ->assertSeeHtml('disabled data-action="approve-registration"');

        // The server still refuses a second decision.
        $component->call('approve', $registration->id)->assertReturned(__('crm.registrations.errors.already_reviewed'));
    }

    public function test_check_stir_again_needs_the_approve_permission_and_is_throttled(): void
    {
        $registration = $this->pending();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(['crm.access', 'registrations.view']);

        Livewire::actingAs($viewer)->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertDontSee('data-action="recheck-stir"', false)
            ->call('recheckStir', $registration->id)
            ->assertForbidden();

        $component = Livewire::actingAs($this->staff())->test(Index::class);
        foreach (range(1, 10) as $attempt) {
            $component->call('recheckStir', $registration->id)->assertSet('notice', __('crm.registrations.stir_check.notice.not_configured'));
        }
        $component->call('recheckStir', $registration->id);
        $this->assertStringStartsWith(explode(':seconds', __('crm.registrations.stir_check.notice.throttled'))[0], (string) $component->get('notice'));
    }

    public function test_an_empty_reject_message_is_named_as_the_message(): void
    {
        $registration = $this->pending();

        $reject = collect($this->dialogs(Livewire::actingAs($this->staff())->test(Index::class)->call('openRegistration', $registration->id)->html()))->firstWhere('tone', 'danger');
        $this->assertSame(__('crm.registrations.errors.message_required'), $reject['reasonError']);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('reject', $registration->id, 'other', '')
            ->assertReturned(__('crm.registrations.errors.message_required'));

        foreach (['en', 'ru', 'uz'] as $locale) {
            $this->assertNotSame(__('crm.confirm.reason_required', [], $locale), __('crm.registrations.errors.message_required', [], $locale));
        }
    }

    public function test_the_page_polls_every_30_seconds(): void
    {
        $this->actingAs($this->staff())->get(route('crm.registrations'))->assertSee('wire:poll.30s.visible', false);
    }

    public function test_a_registration_already_decided_when_opened_is_simply_read_only(): void
    {
        $reviewer = $this->staff('sales-manager');
        $registration = CompanyRegistration::factory()->rejected()->create([
            'reviewed_by' => $reviewer->id, 'rejection_reason_code' => 'duplicate', 'rejection_reason' => 'Siz allaqachon roʻyxatdan oʻtgansiz.',
        ]);

        Livewire::actingAs($this->staff())->test(Index::class)
            ->call('openRegistration', $registration->id)
            ->assertDontSee('data-decided-meanwhile', false)
            ->assertSee(RegistrationRejectReason::Duplicate->label())
            ->assertSee('Siz allaqachon roʻyxatdan oʻtgansiz.');
    }
}
