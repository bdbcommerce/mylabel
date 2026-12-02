<?php

namespace Tests\Feature\Tasks;

use App\Enums\TaskStatus;
use App\Livewire\Crm\Tasks\Index;
use App\Livewire\Crm\Tasks\RecordTasks;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskWorkflow;
use App\Services\Telegram\NavBadges;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Orders\OrderFixtures;
use Tests\TestCase;

/**
 * S15 Part B: the tasks list, dialog, sheet and the Vazifalar section on record pages (spec screens 10–14) per role,
 * incl. the linked-record label rules (no client name / amount for a record the viewer can't open, "Kompaniya
 * (ruxsat yoʻq)" for an investor-only company) and the courier's defaults.
 */
class TaskScreensTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->travelTo(now()->setTime(10, 0));
    }

    private function task(User $author, array $data = []): Task
    {
        return app(TaskWorkflow::class)->create($author, ['title' => 'Mijozga qoʻngʻiroq qilish', 'due_date' => today()->addDay()->toDateString(), ...$data])->fresh();
    }

    public function test_every_staff_role_opens_the_tasks_list_and_the_sidebar_item_sits_under_overview(): void
    {
        $tech = User::factory()->create()->assignRole('technical-service');
        $buyer = User::factory()->create()->assignRole('purchase-manager');

        foreach ([$this->admin, $this->salesManager, $this->operator, $this->finance, $this->courier, $tech, $buyer] as $user) {
            $this->actingAs($user)->get(route('crm.tasks'))->assertOk()->assertSee(__('tasks_ui.new'));
        }

        $this->assertSame(['dashboard', 'tasks', 'kpi'], config('crm.groups.overview'));
        $this->assertNotContains('tasks', config('crm.groups.operations'));
        $this->actingAs($this->courier)->get(route('crm.tasks'))->assertSee('data-courier-tasks-nav', false);

        $customer = User::factory()->create()->assignRole('customer');
        $this->actingAs($customer)->get(route('crm.tasks'))->assertForbidden();
    }

    public function test_chips_search_and_admin_chips(): void
    {
        $mine = $this->task($this->operator, ['title' => 'Oʻzimga vazifa']);
        $given = $this->task($this->operator, ['title' => 'Berilgan vazifa', 'assignee_id' => $this->finance->id]);
        $overdue = $this->task($this->operator, ['title' => 'Kechikkan vazifa']);
        $this->travel(2)->days();

        Livewire::actingAs($this->operator)->test(Index::class)
            ->assertSee(['Oʻzimga vazifa', 'Kechikkan vazifa'])->assertDontSee('Berilgan vazifa')
            ->call('setFilter', 'by_me')->assertSee('Berilgan vazifa')
            ->call('setFilter', 'overdue')->assertSee('Kechikkan vazifa')
            ->call('setFilter', 'all')->assertSet('filter', 'mine')
            ->set('search', 'berilgan')->assertDontSee('Oʻzimga vazifa');

        $this->finance->syncRoles([]);
        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('setFilter', 'assignee_inactive')->assertSet('filter', 'assignee_inactive')
            ->assertSee('Berilgan vazifa')->assertSee(__('tasks_ui.flags.assignee_inactive'))->assertDontSee('Oʻzimga vazifa');

        $this->assertSame(TaskStatus::Open, $mine->status);
        $this->assertNotNull($given);
        $this->assertNotNull($overdue);
    }

    public function test_search_covers_the_linked_record_number_never_the_description(): void
    {
        $order = $this->newOrder();
        $this->task($this->operator, ['title' => 'Hisobni yuborish', 'description' => 'maxfiy-matn', 'record_type' => 'order', 'record_id' => $order->id]);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->set('search', $order->number)->assertSee('Hisobni yuborish')
            ->set('search', 'maxfiy-matn')->assertDontSee('Hisobni yuborish');
    }

    public function test_the_dialog_creates_a_task_with_errors_quick_due_and_a_linked_record(): void
    {
        $order = $this->newOrder();

        Livewire::actingAs($this->operator)->test(Index::class)
            ->call('openCreate')->assertSet('taskDialog', true)
            ->assertSee(__('tasks_ui.dialog.self', ['name' => $this->operator->name]))
            ->call('saveTask')->assertHasErrors(['taskTitle', 'dueDate'])->assertSee('data-task-errors', false)
            ->set('taskTitle', 'Hisob-faktura nusxasi')
            ->call('quickDue', 'tomorrow')->assertSet('dueDate', today()->addDay()->toDateString())
            ->set('recordSearch', $order->number)
            ->assertSee('data-record-option="order:'.$order->id.'"', false)
            ->call('pickRecord', 'order', $order->id)
            ->assertSee('data-picked-record', false)
            ->set('assigneeId', (string) $this->salesManager->id)
            ->call('saveTask')->assertHasNoErrors()->assertSet('taskDialog', false)
            ->assertSee(__('tasks_ui.flash.created'));

        $task = Task::query()->where('title', 'Hisob-faktura nusxasi')->firstOrFail();
        $this->assertSame('order', $task->taskable_type);
        $this->assertSame($this->salesManager->id, (int) $task->assignee_id);
    }

    public function test_today_after_six_pm_without_a_time_is_refused(): void
    {
        $this->travelTo(now()->setTime(19, 0));

        Livewire::actingAs($this->operator)->test(Index::class)
            ->call('openCreate')->set('taskTitle', 'Kech')->call('quickDue', 'today')
            ->call('saveTask')->assertHasErrors('dueTime');
    }

    public function test_the_assignee_who_cannot_open_the_record_gets_a_warning(): void
    {
        $order = $this->newOrder();

        Livewire::actingAs($this->operator)->test(Index::class)
            ->call('openCreate')->call('pickRecord', 'order', $order->id)
            ->set('assigneeId', (string) $this->courier->id)
            ->assertSee('data-cant-open', false);
    }

    public function test_the_sheet_opens_for_parties_and_admin_only(): void
    {
        $task = $this->task($this->operator, ['assignee_id' => $this->finance->id, 'description' => 'Ichki izoh']);

        $this->actingAs($this->finance)->get(route('crm.tasks', ['task' => $task->id]))->assertOk()->assertSee('Ichki izoh')->assertSee('data-task-sheet', false);
        $this->actingAs($this->admin)->get(route('crm.tasks', ['task' => $task->id]))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.tasks', ['task' => $task->id]))->assertNotFound();
    }

    public function test_commands_from_the_list_and_the_reopen_guard(): void
    {
        $task = $this->task($this->operator, ['assignee_id' => $this->finance->id]);
        $list = Livewire::actingAs($this->finance)->test(Index::class)->assertSee(__('tasks_ui.commands.start'));

        $list->call('startTask', $task->id);
        $this->assertSame(TaskStatus::InProgress, $task->fresh()->status);
        $this->assertNull($list->instance()->completeTask(app(TaskWorkflow::class), $task->id, 'Bajarildi'));
        $this->assertSame(TaskStatus::Done, $task->fresh()->status);

        $this->travel(3)->days();
        $this->assertSame(__('tasks.errors.reopen_new_due'), $list->instance()->reopenTask(app(TaskWorkflow::class), $task->id, 'Yana kerak', []));
        $this->assertNull($list->instance()->reopenTask(app(TaskWorkflow::class), $task->id, 'Yana kerak', ['date' => today()->addDay()->toDateString(), 'time' => '']));
        $this->assertSame(TaskStatus::Open, $task->fresh()->status);

        // Only the author / admin cancels.
        $this->assertNotNull($list->instance()->cancelTask(app(TaskWorkflow::class), $task->id, 'Kerak emas'));
        $author = Livewire::actingAs($this->operator)->test(Index::class)->call('setFilter', 'by_me');
        $this->assertNull($author->instance()->cancelTask(app(TaskWorkflow::class), $task->id, 'Kerak emas'));
        $this->assertSame(TaskStatus::Cancelled, $task->fresh()->status);
    }

    public function test_record_section_shows_plain_rows_to_non_parties_and_details_to_parties(): void
    {
        $order = $this->newOrder();
        $task = $this->task($this->operator, ['title' => 'Qoʻngʻiroq', 'description' => 'Maxfiy tavsif', 'record_type' => 'order', 'record_id' => $order->id]);

        Livewire::actingAs($this->admin)->test(RecordTasks::class, ['hostType' => 'order', 'hostId' => $order->id])
            ->assertSee('data-task-link="'.$task->id.'"', false);

        Livewire::actingAs($this->salesManager)->test(RecordTasks::class, ['hostType' => 'order', 'hostId' => $order->id])
            ->assertSee('Qoʻngʻiroq')->assertSee('data-task-plain', false)->assertDontSee('data-task-link', false)->assertDontSee('Maxfiy tavsif');

        // No access to the record: nothing at all.
        Livewire::actingAs($this->courier)->test(RecordTasks::class, ['hostType' => 'order', 'hostId' => $order->id])
            ->assertDontSee('Qoʻngʻiroq');
    }

    public function test_record_pages_carry_the_section_and_the_count_chip(): void
    {
        $order = $this->newOrder();
        $this->task($this->operator, ['record_type' => 'order', 'record_id' => $order->id]);

        // A new order opens in its editor (orders.show redirects there).
        $this->actingAs($this->operator)->followingRedirects()->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee('data-record-tasks="order:'.$order->id.'"', false)
            ->assertSee('data-tasks-count="order:'.$order->id.'"', false)
            ->assertSee(trans_choice('tasks_ui.count.open', 1, ['n' => 1]))
            ->assertSee('data-add-task', false);

        $this->actingAs($this->operator)->get(route('crm.clients.show', $this->annualClient))->assertOk()
            ->assertSee('data-record-tasks="company:'.$this->annualClient->id.'"', false);
    }

    public function test_labels_never_leak_a_client_name_and_an_investor_only_company_reads_no_access(): void
    {
        $order = $this->newOrder($this->perOrderClient);
        $task = $this->task($this->otherManager, ['title' => 'Boshqa', 'assignee_id' => $this->salesManager->id, 'record_type' => 'order', 'record_id' => $order->id]);

        Livewire::actingAs($this->salesManager)->test(Index::class)
            ->assertSee($order->number)->assertDontSee($this->perOrderClient->displayName())
            ->assertSee('data-record-label="plain"', false);

        $investor = Company::factory()->create(['is_client' => false, 'is_supplier' => false, 'is_investor' => true, 'legal_name' => 'Sarmoya Invest MChJ']);
        $investorTask = Task::create(['title' => 'Investor', 'assignee_id' => $this->operator->id, 'author_id' => $this->admin->id, 'due_at' => now()->addDay(),
            'taskable_type' => 'company', 'taskable_id' => (string) $investor->id, 'status' => TaskStatus::Open]);

        Livewire::actingAs($this->operator)->test(Index::class)
            ->assertSee(__('tasks.record_label.company_no_access'))->assertDontSee('Sarmoya Invest');

        $this->assertNotNull($task);
        $this->assertNotNull($investorTask);
    }

    public function test_courier_links_only_own_deliveries_and_the_creator_is_prefilled(): void
    {
        $delivery = Delivery::factory()->pending()->create(['assigned_user_id' => $this->courier->id, 'created_by' => $this->operator->id]);

        $section = Livewire::actingAs($this->courier)->test(RecordTasks::class, ['hostType' => 'delivery', 'hostId' => $delivery->id])
            ->call('openCreate')
            ->assertSet('assigneeId', (string) $this->operator->id)
            ->assertSet('recordType', 'delivery')
            ->assertSee(__('tasks_ui.dialog.creator', ['name' => $this->operator->name, 'role' => __('crm.roles.operator')]));

        $this->assertSame(['delivery'], $section->instance()->linkableTypes());

        $this->actingAs($this->courier)->get(route('crm.deliveries.show', $delivery))->assertOk()->assertSee('data-courier-tasks', false);
        $this->actingAs($this->courier)->get(route('crm.tasks'))->assertOk()->assertDontSee('data-tasks-table', false);
    }

    public function test_sidebar_badges_for_tasks_and_tenders(): void
    {
        $this->task($this->operator, ['due_date' => today()->toDateString(), 'due_time' => '17:00']);

        $badges = app(NavBadges::class)->for($this->operator);
        $this->assertSame(1, $badges['tasks']);
        $this->assertArrayNotHasKey('tenders', $badges);

        $this->travelTo(now()->setTime(17, 30));
        $badges = app(NavBadges::class)->for($this->operator);
        $this->assertSame(1, $badges['tasks:warn']);
    }
}
