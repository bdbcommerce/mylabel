<?php

namespace Tests\Feature\Tasks;

use App\Jobs\NotifyTaskEvent;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskReminders;
use App\Services\Tasks\TaskWorkflow;
use App\Services\Telegram\BotApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

/**
 * Task notices (S15 T3, review §3.5, spec screen 15): who is told about what, never the actor, never the
 * description or the cancel / reopen reason, staff with Telegram only, the 1-hour reminder and the overdue notice once
 * per due.
 */
class TaskNoticesTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->travelTo(now()->setTime(10, 0));
    }

    private function tasks(): TaskWorkflow
    {
        return app(TaskWorkflow::class);
    }

    private function newTask(User $author, ?User $assignee = null, array $data = []): Task
    {
        return $this->tasks()->create($author, [
            'title' => 'Hisobni tekshirish', 'description' => 'Maxfiy: mijoz telefoni 998901112233',
            'assignee_id' => $assignee?->id, 'due_date' => today()->addDay()->toDateString(), ...$data,
        ])->fresh();
    }

    private function assertNotice(string $kind, User $recipient, int $times = 1): void
    {
        Queue::assertPushed(NotifyTaskEvent::class, fn (NotifyTaskEvent $job): bool => $job->kind === $kind && $job->recipientId === $recipient->id);
        $this->assertSame($times, Queue::pushed(NotifyTaskEvent::class, fn (NotifyTaskEvent $job): bool => $job->kind === $kind)->count(), $kind);
    }

    public function test_assignment_by_someone_else_is_told_and_self_assignment_is_not(): void
    {
        $this->newTask($this->operator);
        Queue::assertNothingPushed();

        $this->newTask($this->operator, $this->salesManager);
        $this->assertNotice('assigned', $this->salesManager);
    }

    public function test_reassign_due_change_cancel_done_and_reopen_go_to_the_right_people(): void
    {
        $task = $this->newTask($this->operator, $this->salesManager);

        $this->tasks()->update($task, $this->operator, ['due_date' => today()->addDays(2)->toDateString()]);
        $this->assertNotice('due_changed', $this->salesManager);

        $this->tasks()->reassign($task->fresh(), $this->operator, $this->otherManager->id);
        $this->assertNotice('reassigned', $this->otherManager);

        // The assignee closes it: the author is told; the assignee reopens it: the author is told.
        $this->tasks()->complete($task->fresh(), $this->otherManager, 'Bajarildi');
        $this->assertNotice('done', $this->operator);
        $this->tasks()->reopen($task->fresh(), $this->otherManager, 'Yana kerak');
        $this->assertNotice('reopened', $this->operator);

        // The author cancels: the assignee is told.
        $this->tasks()->cancel($task->fresh(), $this->operator, 'Kerak emas');
        $this->assertNotice('cancelled', $this->otherManager);
    }

    public function test_nobody_is_told_about_their_own_action_and_admins_get_nothing_extra(): void
    {
        $task = $this->newTask($this->operator, $this->salesManager);
        Queue::fake();

        // The author closes and reopens it themselves: no done / reopened notice (the actor is the recipient).
        $this->tasks()->complete($task, $this->operator);
        $this->tasks()->reopen($task->fresh(), $this->operator, 'Qayta');
        Queue::assertNotPushed(NotifyTaskEvent::class, fn (NotifyTaskEvent $job): bool => in_array($job->kind, ['done', 'reopened'], true));

        // A title edit never notifies.
        $this->tasks()->update($task->fresh(), $this->operator, ['title' => 'Yangi']);
        Queue::assertNotPushed(NotifyTaskEvent::class, fn (NotifyTaskEvent $job): bool => $job->recipientId === $this->admin->id);
        Queue::assertNotPushed(NotifyTaskEvent::class, fn (NotifyTaskEvent $job): bool => $job->kind === 'edited');
    }

    public function test_the_message_never_carries_the_description_or_the_cancel_reason_and_follows_the_language(): void
    {
        $this->salesManager->forceFill(['telegram_chat_id' => 7001, 'locale' => 'en'])->save();
        $order = $this->newOrder();
        $task = $this->newTask($this->operator, $this->salesManager, ['record_type' => 'order', 'record_id' => $order->id]);
        $this->tasks()->cancel($task, $this->operator, 'Maxfiy sabab');

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->twice()->withArgs(function (int $chatId, string $text) use ($order): bool {
            return $chatId === 7001
                && ! str_contains($text, 'Maxfiy')
                && ! str_contains($text, '998901112233')
                && ! str_contains($text, 'Samarqand')
                && str_contains($text, 'Record: Order '.$order->number);
        });

        (new NotifyTaskEvent($task->id, 'assigned', $this->salesManager->id, $this->operator->id))->handle($bot);
        (new NotifyTaskEvent($task->id, 'cancelled', $this->salesManager->id, $this->operator->id))->handle($bot);
    }

    public function test_the_done_result_is_sent_to_the_author(): void
    {
        $this->operator->forceFill(['telegram_chat_id' => 7002, 'locale' => 'uz'])->save();
        $task = $this->newTask($this->operator, $this->salesManager);
        $this->tasks()->complete($task, $this->salesManager, 'Mijoz rozi boʻldi');

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->once()->withArgs(fn (int $chatId, string $text): bool => $chatId === 7002
            && str_contains($text, 'Vazifa bajarildi: Hisobni tekshirish')
            && str_contains($text, 'Natija: Mijoz rozi boʻldi'));

        (new NotifyTaskEvent($task->id, 'done', $this->operator->id, $this->salesManager->id))->handle($bot);
    }

    public function test_no_telegram_or_no_staff_role_means_no_message(): void
    {
        $task = $this->newTask($this->operator, $this->salesManager);
        $bot = Mockery::mock(BotApi::class);
        $bot->shouldNotReceive('sendMessage');

        (new NotifyTaskEvent($task->id, 'assigned', $this->salesManager->id, $this->operator->id))->handle($bot);

        $this->salesManager->forceFill(['telegram_chat_id' => 7001])->save();
        $this->salesManager->syncRoles([]);
        (new NotifyTaskEvent($task->id, 'assigned', $this->salesManager->id, $this->operator->id))->handle($bot);
    }

    public function test_the_one_hour_reminder_fires_once_also_for_self_assigned_tasks(): void
    {
        $task = $this->newTask($this->operator, null, ['due_date' => today()->toDateString(), 'due_time' => '16:00']);
        $this->assertNull($task->remind_sent_at);

        $this->travelTo(now()->setTime(14, 30));
        $this->assertSame(0, app(TaskReminders::class)->remindDueSoon());

        $this->travelTo(now()->setTime(15, 5));
        $this->assertSame(1, app(TaskReminders::class)->remindDueSoon());
        $this->assertNotice('remind', $this->operator);
        $this->assertSame(0, app(TaskReminders::class)->remindDueSoon());
    }

    public function test_no_reminder_for_a_task_created_or_moved_within_the_hour(): void
    {
        $task = $this->newTask($this->operator, $this->salesManager, ['due_date' => today()->toDateString(), 'due_time' => '10:40']);
        $this->assertNotNull($task->remind_sent_at);

        $later = $this->newTask($this->operator, $this->salesManager, ['due_date' => today()->toDateString(), 'due_time' => '17:00']);
        $this->tasks()->update($later, $this->operator, ['due_date' => today()->toDateString(), 'due_time' => '10:30']);
        $this->assertNotNull($later->fresh()->remind_sent_at);

        $this->assertSame(0, app(TaskReminders::class)->remindDueSoon());
    }

    public function test_the_overdue_notice_goes_once_and_a_due_change_rearms_both(): void
    {
        $task = $this->newTask($this->operator, $this->salesManager, ['due_date' => today()->toDateString(), 'due_time' => '17:00']);

        $this->travelTo(today()->addDay()->setTime(9, 0));
        $this->assertSame(1, app(TaskReminders::class)->notifyOverdue());
        $this->assertNotice('overdue', $this->salesManager);
        $this->assertSame(0, app(TaskReminders::class)->notifyOverdue());

        $this->tasks()->update($task->fresh(), $this->operator, ['due_date' => today()->addDay()->toDateString()]);
        $this->assertNull($task->fresh()->overdue_notified_at);
        $this->assertNull($task->fresh()->remind_sent_at);

        // Closed tasks are never reported.
        $this->tasks()->complete($task->fresh(), $this->salesManager);
        $this->travelTo(today()->addDays(3)->setTime(9, 0));
        $this->assertSame(0, app(TaskReminders::class)->notifyOverdue());
    }

    public function test_a_stale_reminder_is_dropped_when_the_job_runs(): void
    {
        $this->salesManager->forceFill(['telegram_chat_id' => 7001])->save();
        $task = $this->newTask($this->operator, $this->salesManager);
        $this->tasks()->complete($task, $this->salesManager);

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldNotReceive('sendMessage');
        (new NotifyTaskEvent($task->id, 'remind', $this->salesManager->id))->handle($bot);
    }

    public function test_schedule_has_the_task_commands(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('tasks:remind')->assertSuccessful();
        $this->artisan('schedule:list')->expectsOutputToContain('tasks:notify-overdue')->assertSuccessful();
        $this->artisan('tasks:remind')->assertSuccessful();
        $this->artisan('tasks:notify-overdue')->assertSuccessful();
    }
}
