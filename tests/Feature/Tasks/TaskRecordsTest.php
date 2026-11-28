<?php

namespace Tests\Feature\Tasks;

use App\Enums\TaskStatus;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Offer;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskQueues;
use App\Services\Tasks\TaskRecords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

/**
 * The linked-record label (spec §4.1 / §4.2, D22), the record-page task list (review Q1, D33) and the Tasks badge
 * (T3, review §3.4).
 */
class TaskRecordsTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
    }

    private function taskAbout($record, User $assignee, array $attributes = []): Task
    {
        return Task::factory()->about($record)->create(['assignee_id' => $assignee->id, 'author_id' => $this->admin->id, ...$attributes]);
    }

    public function test_an_openable_record_is_labelled_with_a_link_and_others_get_type_number_and_status_only(): void
    {
        $order = $this->newOrder();
        $task = $this->taskAbout($order, $this->salesManager);

        $own = TaskRecords::label($task, $this->salesManager);
        $this->assertTrue($own['openable']);
        $this->assertSame(route('crm.orders.show', $order), $own['url']);

        $other = TaskRecords::label($task, $this->otherManager);
        $this->assertFalse($other['openable']);
        $this->assertNull($other['url']);
        $this->assertSame('Buyurtma '.$order->number.' · '.$order->status->label(), $other['label']);
        $this->assertStringNotContainsString('Samarqand', $other['label']);

        $telegram = TaskRecords::label($task, $this->salesManager, telegram: true);
        $this->assertFalse($telegram['openable']);
        $this->assertStringStartsWith('Buyurtma '.$order->number, $telegram['label']);
    }

    public function test_a_company_out_of_reach_or_investor_only_is_company_no_access(): void
    {
        $investor = Company::factory()->investorOnly()->create(['short_name' => 'Maxfiy Invest']);
        $task = $this->taskAbout($investor, $this->operator);

        $this->assertSame('Kompaniya (ruxsat yoʻq)', TaskRecords::label($task, $this->operator)['label']);
        $this->assertSame('Maxfiy Invest', TaskRecords::label($task, $this->finance)['label']);

        $client = $this->taskAbout($this->annualClient, $this->courier);
        $this->assertSame('Kompaniya (ruxsat yoʻq)', TaskRecords::label($client, $this->courier)['label']);
        $this->assertSame('Kompaniya', TaskRecords::label($client, $this->admin, telegram: true)['label']);

        $this->annualClient->delete();
        $archived = TaskRecords::label($client->fresh(), $this->admin);
        $this->assertSame('Samarqand Agro (arxivlangan)', $archived['label']);
        $this->assertNull($archived['url']);
    }

    public function test_deleted_and_archived_offers_are_marked(): void
    {
        $offer = Offer::factory()->create(['company_id' => $this->annualClient->id, 'manager_id' => $this->salesManager->id, 'archived_at' => now()]);
        $task = $this->taskAbout($offer, $this->salesManager);

        $archived = TaskRecords::label($task, $this->salesManager);
        $this->assertTrue($archived['archived']);
        $this->assertTrue($archived['openable']);

        $offer->delete();
        $deleted = TaskRecords::label($task->fresh(), $this->salesManager);
        $this->assertTrue($deleted['deleted']);
        $this->assertSame('Taklif '.$offer->number.' (oʻchirilgan)', $deleted['label']);
        $this->assertNull($deleted['url']);
    }

    public function test_a_courier_sees_a_delivery_outside_their_scope_as_plain_text(): void
    {
        $delivery = Delivery::factory()->pending()->create(['assigned_user_id' => $this->courier->id]);
        $task = $this->taskAbout($delivery, $this->courier);
        $this->assertTrue(TaskRecords::label($task, $this->courier)['openable']);

        $delivery->forceFill(['assigned_user_id' => $this->admin->id])->save();
        $label = TaskRecords::label($task->fresh(), $this->courier);
        $this->assertFalse($label['openable']);
        $this->assertStringStartsWith('Yetkazib berish '.$delivery->number, $label['label']);
    }

    public function test_the_record_page_lists_its_tasks_to_anyone_who_can_open_it_with_details_for_parties(): void
    {
        $order = $this->newOrder();
        $this->taskAbout($order, $this->salesManager, ['due_at' => now()->subHour()]);
        $this->taskAbout($order, $this->otherManager, ['due_at' => now()->addDay()]);
        $this->taskAbout($order, $this->otherManager, ['status' => TaskStatus::Done]);

        $forOperator = TaskQueues::forRecord($order, $this->operator);
        $this->assertSame(2, $forOperator['open']);
        $this->assertTrue($forOperator['overdue']);
        $this->assertCount(3, $forOperator['tasks']);
        $this->assertFalse($forOperator['tasks'][0]['details']);
        $this->assertTrue($forOperator['tasks'][0]['overdue']);
        $this->assertSame(TaskStatus::Done, $forOperator['tasks'][2]['status']);

        $forManager = TaskQueues::forRecord($order, $this->salesManager);
        $this->assertTrue($forManager['tasks'][0]['details']);
        $this->assertTrue(TaskQueues::forRecord($order, $this->admin)['tasks'][1]['details']);

        // Can't open the record → nothing.
        $this->assertSame([], TaskQueues::forRecord($order, $this->otherManager)['tasks']);
        $this->assertSame([], TaskQueues::forRecord($order, $this->courier)['tasks']);
    }

    public function test_the_badge_counts_own_tasks_due_today_or_overdue_and_admin_adds_inactive_assignees(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        Task::factory()->create(['assignee_id' => $this->operator->id, 'due_at' => now()->setTime(17, 0)]);
        Task::factory()->create(['assignee_id' => $this->operator->id, 'due_at' => now()->addDays(2)]);
        Task::factory()->inProgress()->create(['assignee_id' => $this->operator->id, 'due_at' => now()->subDay()]);
        Task::factory()->done()->create(['assignee_id' => $this->operator->id, 'due_at' => now()->subDay()]);
        Task::factory()->create(['assignee_id' => $this->salesManager->id, 'due_at' => now()->addHour()]);

        $this->assertSame(['count' => 2, 'overdue' => true], TaskQueues::badge($this->operator));
        $this->assertSame(['count' => 1, 'overdue' => false], TaskQueues::badge($this->salesManager));
        $this->assertSame(['count' => 0, 'overdue' => false], TaskQueues::badge($this->admin));

        $gone = User::factory()->create();
        Task::factory()->create(['assignee_id' => $gone->id, 'due_at' => now()->addDays(9)]);
        $this->assertSame(1, TaskQueues::badge($this->admin)['count']);
        $this->assertSame(1, TaskQueues::assigneeInactive(Task::query())->count());
        $this->assertSame(0, TaskQueues::badge($this->contact)['count']);
    }
}
