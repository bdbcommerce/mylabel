<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * sessions:prune-guests (DB performance review P4): guest sessions idle for 30+ days are deleted daily; sessions of
 * signed-in users are never touched (only an admin ends those).
 */
class PruneGuestSessionsTest extends TestCase
{
    use RefreshDatabase;

    private function insertSession(string $id, ?int $userId, int $idleDays): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '10.0.0.1',
            'user_agent' => 'Test',
            'payload' => '',
            'last_activity' => now()->subDays($idleDays)->subMinute()->getTimestamp(),
        ]);
    }

    public function test_only_old_guest_sessions_are_deleted(): void
    {
        $user = User::factory()->create();
        $this->insertSession('guest-old', null, 31);
        $this->insertSession('guest-30', null, 30);
        $this->insertSession('guest-recent', null, 2);
        $this->insertSession('staff-ancient', $user->id, 900);

        $this->artisan('sessions:prune-guests')->expectsOutputToContain('Deleted 2 guest session(s).')->assertSuccessful();

        $this->assertSame(['guest-recent', 'staff-ancient'], DB::table('sessions')->orderBy('id')->pluck('id')->all());
    }

    public function test_a_large_backlog_is_deleted_in_chunks(): void
    {
        $rows = collect(range(1, 2500))->map(fn (int $index): array => [
            'id' => "guest-{$index}",
            'user_id' => null,
            'payload' => '',
            'last_activity' => now()->subDays(40)->getTimestamp(),
        ]);
        $rows->chunk(500)->each(fn ($chunk) => DB::table('sessions')->insert($chunk->all()));

        $this->artisan('sessions:prune-guests', ['--days' => 30])->expectsOutputToContain('Deleted 2500 guest session(s).')->assertSuccessful();
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_it_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'sessions:prune-guests'));

        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
    }
}
