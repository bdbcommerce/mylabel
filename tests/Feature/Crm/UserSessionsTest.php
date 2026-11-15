<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Users\Show;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class UserSessionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->operator = User::factory()->create(['name' => 'Olga Operator']);
        $this->operator->assignRole('operator');

        foreach (['laptop' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0', 'phone' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0 Mobile'] as $id => $userAgent) {
            DB::table('sessions')->insert([
                'id' => "session-{$id}",
                'user_id' => $this->operator->id,
                'ip_address' => '10.0.0.5',
                'user_agent' => $userAgent,
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ]);
        }
    }

    public function test_admin_sees_each_device_session_of_a_user(): void
    {
        $this->actingAs($this->admin)
            ->get(route('crm.users.show', $this->operator))
            ->assertOk()
            ->assertSee('Chrome · Windows')
            ->assertSee('Chrome · Android')
            ->assertSee('10.0.0.5');
    }

    public function test_admin_can_end_a_single_session(): void
    {
        Livewire::actingAs($this->admin)
            ->test(Show::class, ['user' => $this->operator])
            ->call('endSession', 'session-phone');

        $this->assertDatabaseMissing('sessions', ['id' => 'session-phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'session-laptop']);
    }

    public function test_end_session_cannot_touch_another_users_session(): void
    {
        Livewire::actingAs($this->admin)
            ->test(Show::class, ['user' => $this->admin])
            ->call('endSession', 'session-phone');

        $this->assertDatabaseHas('sessions', ['id' => 'session-phone']);
    }

    public function test_admin_can_end_all_sessions_and_the_remember_token_rotates(): void
    {
        $this->operator->forceFill(['remember_token' => 'old-token'])->save();

        Livewire::actingAs($this->admin)
            ->test(Show::class, ['user' => $this->operator])
            ->call('endAllSessions');

        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->operator->id)->count());
        $this->assertNotSame('old-token', $this->operator->refresh()->remember_token);
    }

    public function test_admin_can_unlink_a_users_telegram(): void
    {
        $this->operator->forceFill(['telegram_chat_id' => 123, 'telegram_linked_at' => now()])->save();

        Livewire::actingAs($this->admin)
            ->test(Show::class, ['user' => $this->operator])
            ->call('unlinkTelegram');

        $this->assertNull($this->operator->refresh()->telegram_chat_id);
    }

    public function test_non_admin_cannot_open_or_manage_user_sessions(): void
    {
        $this->actingAs($this->operator)
            ->get(route('crm.users.show', $this->admin))
            ->assertForbidden();

        Livewire::actingAs($this->operator)
            ->test(Show::class, ['user' => $this->operator])
            ->assertForbidden();

        $this->assertSame(2, DB::table('sessions')->where('user_id', $this->operator->id)->count());
    }
}
