<?php

namespace Tests\Feature\Tasks;

use App\Enums\DocumentHistoryEvent;
use App\Enums\TaskStatus;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Lead;
use App\Models\Task;
use App\Models\User;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tasks\TaskWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

/**
 * Tasks (S15 T1/T2, review §3, spec §1, user Q-C): every staff role creates; assignee = a staff user or self; due
 * required (empty time = 18:00, never in the past); one linked record the author can open now; the transitions and
 * who may run them; reopen with a passed due needs a new one; edits and reassigns logged; never deleted.
 */
class TaskWorkflowTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $data
     */
    private function newTask(User $author, array $data = []): Task
    {
        return $this->tasks()->create($author, ['title' => 'Mijozga qoʻngʻiroq qilish', 'due_date' => today()->addDay()->toDateString(), ...$data])->fresh();
    }

    public function test_every_staff_role_creates_and_the_default_assignee_is_the_author(): void
    {
        $tech = User::factory()->create()->assignRole('technical-service');
        $buyer = User::factory()->create()->assignRole('purchase-manager');

        foreach ([$this->admin, $this->salesManager, $this->operator, $this->finance, $this->courier, $tech, $buyer] as $user) {
            $task = $this->newTask($user);
            $this->assertSame($user->id, $task->assignee_id);
            $this->assertSame($user->id, $task->author_id);
            $this->assertSame(TaskStatus::Open, $task->status);
        }

        $this->assertSame(7, Task::count());
        $this->assertSame('open', Task::first()->statusHistory()->sole()->to_status);
    }

    public function test_customers_cannot_create_and_cannot_be_assigned(): void
    {
        $customer = $this->contact;

        $this->assertFalse(Gate::forUser($customer)->allows('create', Task::class));
        $this->assertRefused(fn () => $this->newTask($this->operator, ['assignee_id' => $customer->id]));

        $roleless = User::factory()->create();
        $this->assertRefused(fn () => $this->newTask($this->operator, ['assignee_id' => $roleless->id]));
        $this->assertSame($this->salesManager->id, $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id])->assignee_id);
    }

    public function test_due_defaults_to_18_00_and_is_never_in_the_past(): void
    {
        $task = $this->newTask($this->operator);
        $this->assertSame('18:00', $task->due_at->format('H:i'));
        $this->assertSame('09:30', $this->newTask($this->operator, ['due_time' => '09:30'])->due_at->format('H:i'));

        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => today()->subDay()->toDateString()]));
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => today()->toDateString(), 'due_time' => '09:00']));
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => null]));
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_time' => '25:00']));
        // An impossible day is refused, not rolled over into the next month.
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => (today()->year + 1).'-02-31']), 'Sana notoʻgʻri.');
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => (today()->year + 1).'-13-01']), 'Sana notoʻgʻri.');
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => 'ertaga']), 'Sana notoʻgʻri.');

        $this->travelTo(now()->setTime(19, 0));
        $this->assertRefused(fn () => $this->newTask($this->operator, ['due_date' => today()->toDateString()]), 'Bugun soat 18:00 dan oʻtdi: vaqtni kiriting yoki boshqa kunni tanlang.');
    }

    public function test_the_record_must_be_one_the_author_can_open_now(): void
    {
        $order = $this->newOrder($this->perOrderClient, [], $this->otherManager);

        $this->assertRefused(fn () => $this->newTask($this->salesManager, ['record_type' => 'order', 'record_id' => $order->id]));
        $task = $this->newTask($this->otherManager, ['record_type' => 'order', 'record_id' => $order->id]);
        $this->assertSame('order', $task->taskable_type);
        $this->assertSame($order->id, $task->taskable_id);

        $this->assertRefused(fn () => $this->newTask($this->operator, ['record_type' => 'client_invoice', 'record_id' => 1]));

        // Operators have no leads.
        $lead = Lead::factory()->create();
        $this->assertRefused(fn () => $this->newTask($this->operator, ['record_type' => 'lead', 'record_id' => $lead->id]));

        // Investor-only companies exist only for investments.view.
        $investor = Company::factory()->investorOnly()->create();
        $this->assertRefused(fn () => $this->newTask($this->operator, ['record_type' => 'company', 'record_id' => $investor->id]));
        $this->assertSame((string) $investor->id, $this->newTask($this->finance, ['record_type' => 'company', 'record_id' => $investor->id])->taskable_id);
    }

    public function test_a_courier_links_only_deliveries_assigned_to_them(): void
    {
        $own = Delivery::factory()->pending()->create(['assigned_user_id' => $this->courier->id]);
        $other = Delivery::factory()->pending()->create();

        $this->assertSame($own->id, $this->newTask($this->courier, ['record_type' => 'delivery', 'record_id' => $own->id, 'assignee_id' => $this->operator->id])->taskable_id);
        $this->assertRefused(fn () => $this->newTask($this->courier, ['record_type' => 'delivery', 'record_id' => $other->id]));
        $this->assertRefused(fn () => $this->newTask($this->courier, ['record_type' => 'order', 'record_id' => $own->order_id]));
    }

    public function test_start_is_for_the_assignee_only(): void
    {
        $task = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);

        $this->assertForbidden(fn () => $this->tasks()->start($task, $this->operator));
        $this->assertForbidden(fn () => $this->tasks()->start($task, $this->admin));
        $this->assertSame(TaskStatus::InProgress, $this->tasks()->start($task, $this->salesManager)->status);
    }

    public function test_done_by_assignee_author_or_admin_with_a_result(): void
    {
        $task = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);
        $this->assertForbidden(fn () => $this->tasks()->complete($task, $this->otherManager));

        $done = $this->tasks()->complete($task, $this->salesManager, 'Mijoz rozi');
        $this->assertSame(TaskStatus::Done, $done->status);
        $this->assertSame($this->salesManager->id, $done->completed_by);
        $this->assertNotNull($done->completed_at);
        $this->assertSame('Mijoz rozi', $done->result_comment);

        $byAuthor = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);
        $this->tasks()->complete($byAuthor, $this->operator);
        $byAdmin = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);
        $this->tasks()->complete($byAdmin, $this->admin);
        $this->assertSame(3, Task::where('status', TaskStatus::Done)->count());
    }

    public function test_cancel_by_author_or_admin_with_a_reason(): void
    {
        $task = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);

        $this->assertForbidden(fn () => $this->tasks()->cancel($task, $this->salesManager, 'x'));
        $this->assertRefused(fn () => $this->tasks()->cancel($task, $this->operator, ' '));

        $cancelled = $this->tasks()->cancel($task, $this->operator, 'Mijoz oʻzi qoʻngʻiroq qildi');
        $this->assertSame('Mijoz oʻzi qoʻngʻiroq qildi', $cancelled->cancel_reason);
        $this->assertSame('Mijoz oʻzi qoʻngʻiroq qildi', $task->statusHistory()->where('to_status', 'cancelled')->sole()->comment);

        $this->assertSame(TaskStatus::Cancelled, $this->tasks()->cancel($this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]), $this->admin, 'Admin')->status);
    }

    public function test_reopen_by_author_assignee_or_admin_with_a_reason_and_resets_the_markers(): void
    {
        $task = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);
        $this->tasks()->complete($task, $this->salesManager, 'OK');
        $task->forceFill(['remind_sent_at' => now(), 'overdue_notified_at' => now()])->save();

        $this->assertForbidden(fn () => $this->tasks()->reopen($task->fresh(), $this->otherManager, 'x'));
        $this->assertRefused(fn () => $this->tasks()->reopen($task->fresh(), $this->salesManager, ''));

        $open = $this->tasks()->reopen($task->fresh(), $this->salesManager, 'Mijoz yana soʻradi');
        $this->assertSame(TaskStatus::Open, $open->status);
        $this->assertNull($open->remind_sent_at);
        $this->assertNull($open->overdue_notified_at);
        $this->assertNull($open->completed_at);
        $this->assertNull($open->result_comment);
        $row = $task->statusHistory()->latest('id')->first();
        $this->assertSame(DocumentHistoryEvent::Reopened, $row->event);
        $this->assertSame('Mijoz yana soʻradi', $row->comment);
    }

    public function test_reopening_a_task_whose_due_passed_requires_a_new_due(): void
    {
        $task = $this->newTask($this->operator, ['due_date' => today()->toDateString(), 'due_time' => '12:00']);
        $this->tasks()->complete($task, $this->operator);
        $this->travelTo(now()->setTime(15, 0));

        $this->assertTrue(TaskWorkflow::reopenNeedsNewDue($task->fresh()));
        $this->assertRefused(fn () => $this->tasks()->reopen($task->fresh(), $this->operator, 'Qayta'), 'Muddat oʻtgan: qayta ochish uchun yangi muddat kiriting.');
        $this->assertRefused(fn () => $this->tasks()->reopen($task->fresh(), $this->operator, 'Qayta', today()->toDateString(), '14:00'));

        $open = $this->tasks()->reopen($task->fresh(), $this->operator, 'Qayta', today()->addDay()->toDateString());
        $this->assertSame(today()->addDay()->setTime(18, 0)->toIso8601String(), $open->due_at->toIso8601String());
    }

    public function test_edit_and_reassign_by_author_or_admin_while_open_are_logged(): void
    {
        $task = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);

        $this->assertForbidden(fn () => $this->tasks()->update($task, $this->salesManager, ['title' => 'x']));

        $this->tasks()->update($task, $this->operator, ['title' => 'Yangi nom', 'description' => 'Batafsil']);
        $this->assertEquals(['fields' => ['title', 'description']], $task->statusHistory()->where('event', DocumentHistoryEvent::Edited)->sole()->meta);

        $this->tasks()->update($task->fresh(), $this->operator, ['due_date' => today()->addDays(3)->toDateString(), 'due_time' => '11:00']);
        $this->assertSame(1, $task->statusHistory()->where('event', DocumentHistoryEvent::DueChanged)->count());

        $this->tasks()->reassign($task->fresh(), $this->admin, $this->otherManager->id);
        $this->assertEquals(['old' => $this->salesManager->id, 'new' => $this->otherManager->id], $task->statusHistory()->where('event', DocumentHistoryEvent::Reassigned)->sole()->meta);
        $this->assertRefused(fn () => $this->tasks()->reassign($task->fresh(), $this->admin, $this->contact->id));

        $this->tasks()->complete($task->fresh(), $this->otherManager);
        $this->assertForbidden(fn () => $this->tasks()->update($task->fresh(), $this->operator, ['title' => 'z']));
    }

    public function test_an_overdue_task_can_be_edited_without_moving_its_due(): void
    {
        $task = $this->newTask($this->operator, ['due_date' => today()->toDateString(), 'due_time' => '12:00']);
        $this->travelTo(now()->setTime(13, 0));

        $this->tasks()->update($task, $this->operator, ['title' => 'Kechikdi', 'due_date' => today()->toDateString(), 'due_time' => '12:00']);
        $this->assertSame('Kechikdi', $task->fresh()->title);
        $this->assertRefused(fn () => $this->tasks()->update($task->fresh(), $this->operator, ['due_date' => today()->toDateString(), 'due_time' => '12:30']));
    }

    public function test_visibility_is_assignee_or_author_and_admin_all(): void
    {
        $task = $this->newTask($this->operator, ['assignee_id' => $this->salesManager->id]);

        $this->assertSame([$task->id], Task::query()->visibleTo($this->operator)->pluck('id')->all());
        $this->assertSame([$task->id], Task::query()->visibleTo($this->salesManager)->pluck('id')->all());
        $this->assertSame([], Task::query()->visibleTo($this->otherManager)->pluck('id')->all());
        $this->assertSame([$task->id], Task::query()->visibleTo($this->admin)->pluck('id')->all());
        $this->assertSame(404, Gate::forUser($this->finance)->inspect('view', $task)->status());
        $this->assertSame([], Task::query()->visibleTo($this->contact)->pluck('id')->all());
    }

    private function assertRefused(callable $action, ?string $message = null): void
    {
        try {
            $action();
        } catch (TransitionNotAllowed $exception) {
            if ($message !== null) {
                $this->assertSame($message, $exception->getMessage());
            }

            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The action was not refused.');
    }

    private function assertForbidden(callable $action): void
    {
        try {
            $action();
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The action was allowed.');
    }
}
