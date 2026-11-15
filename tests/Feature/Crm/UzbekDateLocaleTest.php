<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Users\Index as UsersIndex;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class UzbekDateLocaleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        config(['app.locale' => 'uz']);
    }

    private function staff(string $role, string $name, ?string $locale = null): User
    {
        $user = User::factory()->create(['name' => $name, 'created_at' => Carbon::create(2026, 10, 15, 9)]);
        $user->forceFill(['locale' => $locale])->save();
        $user->assignRole($role);

        return $user;
    }

    public function test_users_list_shows_latin_uzbek_month_names(): void
    {
        $this->actingAs($this->staff('admin', 'Aziz Admin'))
            ->get(route('crm.users'))
            ->assertOk()
            ->assertSee('<html lang="uz">', false)
            ->assertSee('15 Okt 2026')
            ->assertDontSee('окт');
    }

    public function test_session_last_activity_is_a_latin_uzbek_relative_time(): void
    {
        $admin = $this->staff('admin', 'Aziz Admin');
        $operator = $this->staff('operator', 'Olga Operator');

        DB::table('sessions')->insert([
            'id' => 'session-laptop',
            'user_id' => $operator->id,
            'ip_address' => '10.0.0.5',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0',
            'payload' => '',
            'last_activity' => now()->subMinutes(5)->getTimestamp(),
        ]);

        $this->actingAs($admin)
            ->get(route('crm.users.show', $operator))
            ->assertOk()
            ->assertSee('5 daqiqa avval')
            ->assertDontSee('аввал');
    }

    public function test_switching_locale_at_runtime_keeps_dates_latin_for_uzbek_and_cyrillic_for_russian(): void
    {
        $date = Carbon::create(2026, 10, 15);

        App::setLocale('ru');
        $this->assertSame('15 окт 2026', $date->translatedFormat('j M Y'));

        App::setLocale('uz');
        $this->assertSame('uz', App::getLocale());
        $this->assertSame('15 Okt 2026', $date->translatedFormat('j M Y'));
        $this->assertSame('1 soniya avval', now()->subSecond()->diffForHumans());
    }

    public function test_livewire_rerender_under_uzbek_keeps_latin_dates(): void
    {
        $this->actingAs($this->staff('admin', 'Aziz Admin', 'uz'));
        App::setLocale('uz');

        Livewire::test(UsersIndex::class)
            ->set('search', 'Aziz')
            ->assertSee('15 Okt 2026')
            ->assertDontSee('окт');
    }
}
