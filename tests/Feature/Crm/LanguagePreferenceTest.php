<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Auth\Login;
use App\Livewire\Crm\Profile;
use App\Livewire\Crm\Users\Show;
use App\Models\User;
use App\Services\Telegram\UpdateHandler;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class LanguagePreferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        config(['app.locale' => 'uz']);
    }

    private function staff(string $role = 'operator', ?string $locale = null): User
    {
        $user = User::factory()->create();
        $user->forceFill(['locale' => $locale])->save();
        $user->assignRole($role);

        return $user;
    }

    public function test_login_page_defaults_to_uzbek_and_offers_three_languages(): void
    {
        $this->get(route('crm.login'))
            ->assertOk()
            ->assertSee('<html lang="uz">', false)
            ->assertSee('Kirish')
            ->assertSee(route('locale', 'uz'))
            ->assertSee(route('locale', 'ru'))
            ->assertSee(route('locale', 'en'));
    }

    public function test_guest_can_switch_the_login_page_language(): void
    {
        $this->get(route('locale', 'ru'))->assertSessionHas('locale', 'ru');

        $this->get(route('crm.login'))->assertSee('<html lang="ru">', false)->assertSee('Вход');
    }

    public function test_signed_in_user_sees_the_crm_in_their_profile_language(): void
    {
        $this->actingAs($this->staff(locale: 'ru'))
            ->get(route('crm.dashboard'))
            ->assertSee('<html lang="ru">', false)
            ->assertSee('Дашборд');
    }

    public function test_user_without_a_saved_language_gets_uzbek(): void
    {
        $this->actingAs($this->staff())
            ->get(route('crm.dashboard'))
            ->assertSee('<html lang="uz">', false)
            ->assertSee('Boshqaruv paneli');
    }

    public function test_crm_top_bar_has_no_language_switch(): void
    {
        $this->actingAs($this->staff())
            ->get(route('crm.dashboard'))
            ->assertDontSee(route('locale', 'ru'));
    }

    public function test_user_changes_their_language_in_the_profile(): void
    {
        $user = $this->staff();

        Livewire::actingAs($user)
            ->test(Profile::class)
            ->assertSet('locale', 'uz')
            ->set('locale', 'en')
            ->assertRedirect(route('crm.profile'));

        $this->assertSame('en', $user->refresh()->locale);
    }

    public function test_profile_rejects_an_unsupported_language(): void
    {
        $user = $this->staff();

        Livewire::actingAs($user)->test(Profile::class)->set('locale', 'de')->assertHasErrors('locale');

        $this->assertNull($user->refresh()->locale);
    }

    public function test_admin_sets_another_users_language(): void
    {
        $operator = $this->staff();

        Livewire::actingAs($this->staff('admin'))
            ->test(Show::class, ['user' => $operator])
            ->set('locale', 'ru')
            ->assertHasNoErrors();

        $this->assertSame('ru', $operator->refresh()->locale);
    }

    public function test_login_code_is_sent_in_the_users_language(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $user = $this->staff(locale: 'ru');
        $user->forceFill(['phone' => '998901234567', 'telegram_chat_id' => 777])->save();

        Livewire::test(Login::class)->set('phone', '+998 90 123 45 67')->call('sendCode');

        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Ваш код для входа в CRM'));
    }

    public function test_a_user_without_a_saved_language_falls_back_to_the_app_default_not_the_current_language(): void
    {
        $user = $this->staff();

        app()->setLocale('ru');

        $this->assertSame('ru', config('app.locale'), 'setLocale overwrites app.locale, which is why it is not the default');
        $this->assertSame('uz', $user->preferredLocale());
    }

    public function test_login_code_for_a_user_without_a_language_is_uzbek_even_from_a_russian_login_page(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $user = $this->staff();
        $user->forceFill(['phone' => '998901234567', 'telegram_chat_id' => 777])->save();

        $this->get(route('locale', 'ru'));
        app()->setLocale('ru');

        Livewire::test(Login::class)->set('phone', '+998 90 123 45 67')->call('sendCode');

        Http::assertSent(fn (Request $request) => ! str_contains($request['text'], 'Ваш код для входа в CRM'));
        Http::assertSentCount(1);
    }

    public function test_bot_replies_in_the_app_default_for_an_unsupported_telegram_language(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'ResellerCrmBot',
            'services.telegram.webhook_secret' => 'secret',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        app()->setLocale('ru');

        $this->postJson(route('telegram.webhook'), [
            'message' => [
                'chat' => ['id' => 4243],
                'from' => ['id' => 4243, 'language_code' => 'de'],
                'text' => '/start '.str_repeat('a', 32),
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'secret'])->assertOk();

        Http::assertSent(fn (Request $request) => $request['text'] === trans('telegram.link_expired', [], 'uz'));
    }

    public function test_bot_linking_replies_in_the_users_language(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.bot_username' => 'ResellerCrmBot',
            'services.telegram.webhook_secret' => 'secret',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);

        $user = $this->staff(locale: 'uz');
        $token = str(UpdateHandler::linkUrlFor($user))->after('?start=')->toString();

        $this->postJson(route('telegram.webhook'), [
            'message' => [
                'chat' => ['id' => 4242],
                'from' => ['id' => 4242, 'language_code' => 'en'],
                'text' => '/start '.$token,
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'secret'])->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Assalomu alaykum'));
    }
}
