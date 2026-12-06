<?php

namespace Tests\Feature\Crm;

use App\Enums\OneCSyncType;
use App\Enums\SyncTrigger;
use App\Jobs\NotifyTaskEvent;
use App\Jobs\ParseSupplierInvoice;
use App\Jobs\PushOfferToOneC;
use App\Jobs\RunOneCSync;
use App\Livewire\Crm\Auth\Login;
use App\Models\User;
use App\Services\System\CronHeartbeat;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use ReflectionClass;
use Tests\TestCase;

/**
 * S16 Part A: cron only (no permanent worker). The scheduler drains both database queues every minute, without
 * overlap and with an expiring lock; long jobs run on their own connection; the login code never waits for a worker;
 * the heartbeat records when cron last ran and a downtime.
 */
class CronOnlyQueueTest extends TestCase
{
    use RefreshDatabase;

    private function event(string $name): Event
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === $name);
        $this->assertNotNull($event, "schedule entry {$name}");

        return $event;
    }

    public function test_both_queues_are_drained_every_minute_without_overlap_and_stop_when_empty(): void
    {
        foreach (['queue:default' => ['database', 'default', 55, 2], 'queue:long' => ['database_long', 'long', 900, 20]] as $name => [$connection, $queue, $timeout, $lock]) {
            $event = $this->event($name);

            $this->assertSame('* * * * *', $event->expression);
            $this->assertTrue($event->withoutOverlapping, $name);
            $this->assertSame($lock, $event->expiresAt, "{$name}: the overlap lock expires");
            $this->assertTrue($event->runInBackground, "{$name}: one queue never delays the other or the scheduler");
            $this->assertStringContainsString("queue:work {$connection} --queue={$queue} --stop-when-empty --max-time=50 --timeout={$timeout}", $event->command);
        }
    }

    public function test_the_queue_entries_only_run_with_the_database_driver(): void
    {
        config(['queue.default' => 'sync']);
        $this->assertFalse($this->event('queue:default')->filtersPass($this->app));
        $this->assertFalse($this->event('queue:long')->filtersPass($this->app));

        config(['queue.default' => 'database']);
        $this->assertTrue($this->event('queue:default')->filtersPass($this->app));
        $this->assertTrue($this->event('queue:long')->filtersPass($this->app));
    }

    public function test_retry_after_outlasts_each_worker_timeout(): void
    {
        $this->assertGreaterThan(55, config('queue.connections.database.retry_after'));
        $this->assertGreaterThan(900, config('queue.connections.database_long.retry_after'));
        $this->assertSame('long', config('queue.connections.database_long.queue'));

        foreach ([RunOneCSync::class, ParseSupplierInvoice::class] as $job) {
            $timeout = (new ReflectionClass($job))->getDefaultProperties()['timeout'] ?? null;
            $this->assertNotNull($timeout);
            $this->assertLessThanOrEqual(900, $timeout, $job);
        }
    }

    public function test_long_jobs_go_to_the_long_connection_and_notices_stay_on_the_short_one(): void
    {
        config(['queue.default' => 'database']);

        $run = new RunOneCSync(OneCSyncType::Products, SyncTrigger::Schedule);
        $this->assertSame('database_long', $run->connection);
        $this->assertSame('long', $run->queue);

        $push = new PushOfferToOneC('01J00000000000000000000000');
        $this->assertSame('database_long', $push->connection);

        $this->assertNull((new ReflectionClass(NotifyTaskEvent::class))->getDefaultProperties()['connection'] ?? null);
    }

    public function test_tests_and_local_keep_the_sync_driver(): void
    {
        $this->assertSame('sync', config('queue.default'));

        $run = new RunOneCSync(OneCSyncType::Products, SyncTrigger::Schedule);
        $this->assertNull($run->connection, 'no database_long connection while the default driver is sync');
    }

    public function test_the_telegram_login_code_is_sent_without_a_worker(): void
    {
        $this->seed(RolePermissionSeeder::class);
        config(['services.telegram.bot_token' => 'test-token']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        Queue::fake();

        $user = User::factory()->create()->assignRole('operator');
        $user->forceFill(['phone' => '998901234567', 'telegram_chat_id' => 777])->save();

        Livewire::test(Login::class)->set('phone', '+998 90 123 45 67')->call('sendCode');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'sendMessage'));
        Queue::assertNothingPushed();
    }

    public function test_the_heartbeat_records_the_last_run_and_a_downtime(): void
    {
        $this->assertNull(CronHeartbeat::lastRanAt());

        $this->travelTo(now()->setTime(10, 0));
        app(CronHeartbeat::class)->beat();
        $this->assertSame('10:00', CronHeartbeat::lastRanAt()?->format('H:i'));
        $this->assertNull(Cache::get(CronHeartbeat::DOWNTIME));

        $this->travelTo(now()->setTime(10, 9));
        app(CronHeartbeat::class)->beat();
        $this->assertNull(Cache::get(CronHeartbeat::DOWNTIME), 'a 9-minute gap is not a downtime');

        $this->travelTo(now()->setTime(10, 25));
        app(CronHeartbeat::class)->beat();
        $downtime = Cache::get(CronHeartbeat::DOWNTIME);
        $this->assertIsArray($downtime);
        $this->assertStringContainsString('10:09', (string) $downtime['from']);
        $this->assertStringContainsString('10:25', (string) $downtime['to']);
    }

    public function test_the_heartbeat_pings_its_url_only_when_set(): void
    {
        Http::fake();

        app(CronHeartbeat::class)->beat();
        Http::assertNothingSent();

        config(['one_c.monitoring.heartbeat_url' => 'https://hc.example.test/ping/abc']);
        app(CronHeartbeat::class)->beat();
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://hc.example.test/ping/abc');
    }

    public function test_a_failing_heartbeat_ping_never_breaks_the_run(): void
    {
        config(['one_c.monitoring.heartbeat_url' => 'https://hc.example.test/ping/abc']);
        Http::fake(fn () => throw new ConnectionException('down'));

        app(CronHeartbeat::class)->beat();

        $this->assertNotNull(CronHeartbeat::lastRanAt());
    }

    public function test_the_heartbeat_and_monitor_are_scheduled(): void
    {
        $this->assertSame('* * * * *', $this->event('cron:heartbeat')->expression);

        $monitor = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'one-c:monitor'));
        $this->assertNotNull($monitor);
        $this->assertSame('*/5 * * * *', $monitor->expression);
        $this->assertTrue($monitor->withoutOverlapping);
    }
}
