<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Auth\Login;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TelegramLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    private function linkedUser(string $role = 'operator', string $phone = '996555123456', int $chatId = 111222): User
    {
        $user = User::factory()->create();
        $user->forceFill(['phone' => $phone, 'telegram_chat_id' => $chatId, 'telegram_linked_at' => now()])->save();
        $user->assignRole($role);

        return $user;
    }

    private function sentCode(): string
    {
        $code = null;

        Http::assertSent(function (Request $request) use (&$code) {
            if (preg_match('/<b>(\d{6})<\/b>/', (string) $request['text'], $matches)) {
                $code = $matches[1];
            }

            return $code !== null;
        });

        return $code;
    }

    public function test_code_is_sent_to_the_linked_chat_and_logs_the_user_in(): void
    {
        $user = $this->linkedUser();

        $component = Livewire::test(Login::class)
            ->call('useMethod', 'telegram')
            ->set('phone', '+996 555 123-456')
            ->call('sendCode')
            ->assertSet('codeSent', true);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/bottest-token/sendMessage')
            && $request['chat_id'] === 111222);

        $component->set('code', $this->sentCode())
            ->call('verifyCode')
            ->assertHasNoErrors()
            ->assertRedirect(route('crm.dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_local_number_format_finds_an_internationally_stored_phone(): void
    {
        $user = $this->linkedUser(phone: '996555123456');

        $component = Livewire::test(Login::class)->set('phone', '0555 123 456')->call('sendCode');

        $component->set('code', $this->sentCode())->call('verifyCode')->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_wrong_code_is_rejected(): void
    {
        $this->linkedUser();

        Livewire::test(Login::class)
            ->set('phone', '996555123456')
            ->call('sendCode')
            ->set('code', '000000')
            ->call('verifyCode')
            ->assertHasErrors('code');

        $this->assertGuest();
    }

    public function test_code_is_burned_after_five_wrong_attempts(): void
    {
        $this->linkedUser();

        $component = Livewire::test(Login::class)->set('phone', '996555123456')->call('sendCode');
        $code = $this->sentCode();
        $wrongCode = $code === '111111' ? '222222' : '111111';

        foreach (range(1, 5) as $attempt) {
            $component->set('code', $wrongCode)->call('verifyCode');
        }

        $component->set('code', $code)->call('verifyCode')->assertHasErrors('code');

        $this->assertGuest();
    }

    public function test_unknown_number_gets_the_same_reply_and_nothing_is_sent(): void
    {
        Livewire::test(Login::class)
            ->set('phone', '996700000000')
            ->call('sendCode')
            ->assertSet('codeSent', true)
            ->assertHasNoErrors();

        Http::assertNothingSent();
    }

    public function test_customer_cannot_get_a_crm_login_code(): void
    {
        $this->linkedUser(role: 'customer');

        Livewire::test(Login::class)->set('phone', '996555123456')->call('sendCode');

        Http::assertNothingSent();
    }

    public function test_resend_is_held_back_during_the_cooldown(): void
    {
        $this->linkedUser();

        Livewire::test(Login::class)
            ->set('phone', '996555123456')
            ->call('sendCode')
            ->call('sendCode');

        Http::assertSentCount(1);
    }

    public function test_code_requests_are_throttled_per_number(): void
    {
        $component = Livewire::test(Login::class)->set('phone', '996700000000');

        foreach (range(1, 5) as $attempt) {
            $component->call('sendCode');
        }

        $component->call('sendCode')->assertHasErrors('phone');
    }
}
