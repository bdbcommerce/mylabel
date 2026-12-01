<?php

namespace Tests\Feature\Tenders;

use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\TaskStatus;
use App\Enums\TenderStatus;
use App\Jobs\NotifyTaskEvent;
use App\Livewire\Crm\Offers\Show as OfferShow;
use App\Livewire\Crm\Orders\Form as OrderForm;
use App\Livewire\Crm\Tasks\Index as TasksIndex;
use App\Livewire\Crm\Tasks\RecordTasks;
use App\Livewire\Crm\Tenders\Show as TenderShow;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\Lead;
use App\Models\Order;
use App\Models\PriceType;
use App\Models\ProductPrice;
use App\Models\PurchaseOrder;
use App\Models\ServiceTicket;
use App\Models\Task;
use App\Models\User;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tasks\TaskRecords;
use App\Services\Tasks\TaskWorkflow;
use App\Services\Tenders\TenderFiles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * QA probes for S15 (independent of the developer's tests). Part A: the one-order rule, the expired bypass, the task
 * link rule per role, notice texts. Part B: role access to the screens, direct Livewire calls, what a non-party and a
 * viewer without access may read on screen, the courier's screens, the order editor after a price-type change.
 */
class TendersTasksQaTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    private User $technician;

    private User $purchaser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
        $this->technician = User::factory()->create(['name' => 'Timur Texnik'])->assignRole('technical-service');
        $this->purchaser = User::factory()->create(['name' => 'Parviz Xarid'])->assignRole('purchase-manager');
        Queue::fake();
    }

    private function refused(callable $action): bool
    {
        try {
            $action();
        } catch (TransitionNotAllowed|AuthorizationException|NotFoundHttpException) {
            return true;
        }

        return false;
    }

    private function customerAccepts($offer): Order
    {
        return app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Ali Valiyev', '998901234567', '1.1.1.1', 'UA'));
    }

    public function test_won_and_customer_acceptance_in_either_order_give_exactly_one_order(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $order = $this->customerAccepts($offer);
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);
        $this->assertTrue($this->tenders()->won($tender, $this->salesManager)->is($order));
        $this->assertSame(1, Order::withTrashed()->where('offer_id', $offer->id)->count());

        [$tender2, $offer2] = $this->submittedTender();
        $this->assertSame(OrderStatus::New, $this->tenders()->won($tender2, $this->salesManager)->status);
        $this->assertTrue($this->refused(fn () => $this->customerAccepts($offer2->fresh())));
        $this->assertTrue($this->refused(fn () => $this->tenders()->won($tender2->fresh(), $this->salesManager)));
        $this->assertSame(1, Order::withTrashed()->where('offer_id', $offer2->id)->count());
    }

    public function test_the_expired_bypass_exists_only_on_the_tender_path(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $offer->forceFill(['status' => OfferStatus::Expired, 'valid_until' => today()->subDays(3)])->save();
        $free = $this->sentOfferFor();
        $free->forceFill(['valid_until' => today()->subDay()])->save();

        $this->assertTrue($this->refused(fn () => $this->customerAccepts($offer->fresh())));
        $this->assertTrue($this->refused(fn () => app(OfferWorkflow::class)->accept($free->fresh(), $this->admin)));
        $this->assertTrue($this->refused(fn () => $this->customerAccepts($free->fresh())));
        $this->assertSame(0, Order::count());

        $this->tenders()->won($tender, $this->salesManager);
        $row = $offer->statusHistory()->latest('id')->first();
        $this->assertSame('expired', $row->from_status);
        $this->assertTrue((bool) ($row->meta['won_after_expiry'] ?? false));
    }

    public function test_create_order_by_the_livewire_action_is_refused_and_the_customer_link_still_works(): void
    {
        [$tender, $offer] = $this->submittedTender();

        foreach ([$this->admin, $this->salesManager, $this->operator] as $user) {
            Livewire::actingAs($user)->test(OfferShow::class, ['offer' => $offer])->call('createOrder');
            $this->assertSame(0, Order::count(), $user->name);
        }

        auth()->logout();
        $this->app['auth']->forgetGuards();
        $this->post(route('offers.public.accept', ['link' => $offer->publicSlug()]), ['customer_name' => 'Ali Valiyev', 'customer_phone' => '+998 90 123 45 67']);
        $this->assertSame(1, Order::where('offer_id', $offer->id)->count());
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);
    }

    public function test_the_task_link_rule_equals_can_open_for_every_role(): void
    {
        $records = [
            'lead' => ['lead', Lead::factory()->create(['manager_id' => null])],
            'takenLead' => ['lead', Lead::factory()->create(['manager_id' => $this->otherManager->id])],
            'tender' => ['tender', $this->newTender()],
            'company' => ['company', $this->annualClient],
            'investor' => ['company', Company::factory()->investorOnly()->create()],
            'offer' => ['offer', $this->draftOfferFor()],
            'order' => ['order', $this->newOrder(null, [[$this->printer, 1]], $this->salesManager)],
            'ownDelivery' => ['delivery', Delivery::factory()->pending()->create(['assigned_user_id' => $this->courier->id])],
            'otherDelivery' => ['delivery', Delivery::factory()->pending()->create()],
            'po' => ['purchase_order', PurchaseOrder::factory()->create()],
            'ticket' => ['service_ticket', ServiceTicket::factory()->create(['company_id' => $this->annualClient->id])],
        ];
        $users = ['admin' => $this->admin, 'sm' => $this->salesManager, 'sm2' => $this->otherManager, 'operator' => $this->operator, 'finance' => $this->finance,
            'courier' => $this->courier, 'tech' => $this->technician, 'purchase' => $this->purchaser];
        $matrix = [];

        foreach ($users as $name => $user) {
            foreach ($records as $key => [$type, $record]) {
                $linked = ! $this->refused(fn () => app(TaskWorkflow::class)->create($user, ['title' => 'QA', 'due_date' => today()->addDay()->toDateString(), 'record_type' => $type, 'record_id' => $record->getKey()]));
                $this->assertSame(TaskRecords::canOpen($user, $record), $linked, "$name / $key");
                $matrix[$name][$key] = $linked;
            }
        }

        $this->assertSame(['ownDelivery'], array_keys(array_filter($matrix['courier'])));
        $this->assertFalse($matrix['operator']['lead'] || $matrix['operator']['tender'] || $matrix['operator']['investor']);
        $this->assertFalse($matrix['sm']['takenLead'] || $matrix['sm']['investor'] || $matrix['sm2']['tender'] || $matrix['sm2']['order'] || $matrix['purchase']['order']);
        $this->assertTrue($matrix['finance']['investor']);
    }

    public function test_notice_texts_never_carry_description_reasons_or_names(): void
    {
        $order = $this->newOrder(null, [[$this->printer, 1]], $this->salesManager);
        $lead = Lead::factory()->create(['name' => 'Yashirin Ism', 'manager_id' => $this->salesManager->id]);
        $base = ['description' => 'MAXFIY-TAVSIF', 'assignee_id' => $this->operator->id, 'author_id' => $this->salesManager->id, 'cancel_reason' => 'MAXFIY-SABAB', 'result_comment' => 'Natija matni', 'due_at' => now()->addDay()];
        $tasks = [Task::factory()->about($order)->create($base), Task::factory()->about($this->annualClient)->create($base), Task::factory()->about($lead)->create($base)];

        foreach (['assigned', 'reassigned', 'remind', 'overdue', 'done', 'reopened', 'cancelled', 'due_changed'] as $kind) {
            foreach ($tasks as $task) {
                $text = (new NotifyTaskEvent($task->id, $kind, $this->operator->id, $this->salesManager->id, ['old' => now()->toIso8601String()]))->text($task->fresh());
                foreach (['MAXFIY', 'amarqand', 'AMARQAND', 'Yashirin'] as $secret) {
                    $this->assertStringNotContainsString($secret, $text, $kind);
                }
                $this->assertSame($kind === 'done', str_contains($text, 'Natija matni'), $kind);
            }
        }
    }

    public function test_tender_urls_per_role(): void
    {
        $tender = $this->newTender();
        $urls = [route('crm.tenders'), route('crm.tenders.create'), route('crm.tenders.show', $tender), route('crm.tenders.edit', $tender)];

        foreach ([$this->operator, $this->finance, $this->courier, $this->technician, $this->purchaser] as $user) {
            foreach ([0, 2, 3] as $index) {
                $this->actingAs($user)->get($urls[$index])->assertNotFound();
            }
            // The create page answers 403 (as S14 service tickets: list / page 404, create 403).
            $this->actingAs($user)->get($urls[1])->assertForbidden();
            $this->actingAs($user)->get(route('crm.tasks'))->assertOk()->assertDontSee(route('crm.tenders'));
        }

        $this->actingAs($this->otherManager)->get($urls[2])->assertNotFound();
        $this->actingAs($this->otherManager)->get($urls[3])->assertNotFound();
        $this->actingAs($this->otherManager)->get($urls[0])->assertOk()->assertDontSee($tender->title);

        foreach ([$this->salesManager, $this->admin] as $user) {
            foreach ($urls as $url) {
                $this->actingAs($user)->get($url)->assertOk();
            }
        }
    }

    public function test_admin_only_tender_commands_by_direct_livewire_calls(): void
    {
        Storage::fake('local');
        [$tender] = $this->submittedTender();
        $file = app(TenderFiles::class)->upload($tender, UploadedFile::fake()->create('tz.pdf', 10, 'application/pdf'), $this->salesManager);

        $page = Livewire::actingAs($this->salesManager)->test(TenderShow::class, ['tender' => $tender]);
        $page->call('reassignTender', '', (string) $this->otherManager->id);
        $this->assertSame($this->salesManager->id, $tender->fresh()->manager_id);

        $page->call('markLost', '', 'price');
        $this->assertSame(TenderStatus::Lost, $tender->fresh()->status);
        $page->call('reopenTender', '', 'apellyatsiya');
        $this->assertSame(TenderStatus::Lost, $tender->fresh()->status, 'a sales manager never reopens');
        $page->call('deleteTenderFile', $file->id, 'sabab');
        $this->assertNotNull($file->fresh(), 'a final tender file stays for a sales manager');

        $admin = Livewire::actingAs($this->admin)->test(TenderShow::class, ['tender' => $tender->fresh()]);
        $admin->call('deleteTenderFile', $file->id, '');
        $this->assertNotNull($file->fresh(), 'admin needs a reason');
        $admin->call('deleteTenderFile', $file->id, 'Notoʻgʻri fayl');
        $this->assertNull($file->fresh());
        $admin->call('reopenTender', '', 'apellyatsiya');
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);
        $admin->call('reassignTender', '', (string) $this->operator->id);
        $this->assertSame($this->salesManager->id, $tender->fresh()->manager_id, 'an operator can never manage a tender');
        $admin->call('reassignTender', '', (string) $this->otherManager->id);
        $this->assertSame($this->otherManager->id, $tender->fresh()->manager_id);
    }

    public function test_offer_and_order_pages_show_the_tender_without_its_title_to_outsiders(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $tender->forceFill(['title' => 'Sirli tender nomi'])->save();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertOk()
            ->assertSee('data-tender-plain', false)->assertSee('data-tender-hint', false)->assertSee('24111006234')
            ->assertDontSee('Sirli tender nomi')->assertDontSee('data-tender-link', false)->assertDontSee('wire:click="createOrder"', false);

        $order = $this->tenders()->won($tender->fresh(), $this->salesManager);
        // The row sits on the order page; a new order opens in its editor, which has no Tender row (reported to pm).
        app(OrderWorkflow::class)->accept($order->fresh(), $this->salesManager);

        foreach ([$this->operator, $this->finance] as $user) {
            $this->actingAs($user)->followingRedirects()->get(route('crm.orders.show', $order))->assertOk()
                ->assertSee('data-tender-plain', false)->assertSee('24111006234')->assertDontSee('Sirli tender nomi')->assertDontSee('data-tender-link', false);
        }

        $this->actingAs($this->salesManager)->followingRedirects()->get(route('crm.orders.show', $order))->assertOk()->assertSee('data-tender-link', false);
    }

    public function test_a_non_party_cannot_open_or_act_on_a_task_from_the_record_page(): void
    {
        $order = $this->newOrder(null, [[$this->printer, 1]], $this->salesManager);
        $task = app(TaskWorkflow::class)->create($this->salesManager, ['title' => 'Qoʻngʻiroq', 'description' => 'Maxfiy tavsif', 'due_date' => today()->addDay()->toDateString(), 'record_type' => 'order', 'record_id' => $order->id]);

        $section = Livewire::actingAs($this->operator)->test(RecordTasks::class, ['hostType' => 'order', 'hostId' => $order->id])
            ->assertSee('Qoʻngʻiroq')->assertDontSee('Maxfiy tavsif')->assertDontSee('data-task-link', false);

        $section->call('startTask', $task->id)->call('completeTask', $task->id, 'x')->call('cancelTask', $task->id, 'x')->call('reassignTask', $task->id, (string) $this->operator->id);
        $this->assertSame(TaskStatus::Open, $task->fresh()->status);
        $this->assertSame($this->salesManager->id, $task->fresh()->assignee_id);

        Livewire::actingAs($this->operator)->test(RecordTasks::class, ['hostType' => 'order', 'hostId' => $order->id])->call('showTask', $task->id)->assertNotFound();
        Livewire::actingAs($this->operator)->test(RecordTasks::class, ['hostType' => 'order', 'hostId' => $order->id])->call('openEdit', $task->id)->assertNotFound();
        $this->actingAs($this->operator)->get(route('crm.tasks', ['task' => $task->id]))->assertNotFound();
        $this->actingAs($this->admin)->get(route('crm.tasks', ['task' => $task->id]))->assertOk()->assertSee('Maxfiy tavsif');
    }

    public function test_the_task_dialog_never_shows_a_record_the_author_cannot_open(): void
    {
        $tender = $this->newTender(['title' => 'Sirli tender nomi', 'external_ref' => '77700077']);
        $investor = Company::factory()->investorOnly()->create(['short_name' => 'Maxfiy Invest', 'legal_name' => 'Maxfiy Invest MChJ']);
        $otherOrder = $this->newOrder($this->perOrderClient, [[$this->printer, 1]], $this->otherManager);

        foreach ([$this->operator, $this->courier, $this->salesManager] as $user) {
            $dialog = Livewire::actingAs($user)->test(TasksIndex::class)->call('openCreate');

            // Search never returns them.
            $dialog->set('recordSearch', 'Maxfiy')->assertDontSee('Maxfiy Invest');
            if (! $user->is($this->operator)) {
                $dialog->set('recordSearch', $otherOrder->number)->assertDontSee('NAVOIY');
                $dialog->call('pickRecord', 'order', (string) $otherOrder->id)->assertSet('recordId', '');
            }

            // Picking by id is ignored.
            $dialog->call('pickRecord', 'company', (string) $investor->id)->assertSet('recordId', '');

            // Forced form state: no name, and the save is refused.
            $dialog->set('recordType', 'company')->set('recordId', (string) $investor->id)->assertDontSee('Maxfiy Invest')
                ->set('taskTitle', 'QA')->set('dueDate', today()->addDay()->toDateString())->call('saveTask')->assertHasErrors('recordId');
            $this->assertSame(0, Task::count(), $user->name);
        }

        // A tender forced into the dialog by a user without tenders: never the title or the client.
        foreach ([$this->operator, $this->courier] as $user) {
            Livewire::actingAs($user)->test(TasksIndex::class)->call('openCreate')
                ->call('pickRecord', 'tender', (string) $tender->id)->assertSet('recordId', '')
                ->set('recordSearch', '77700077')->assertDontSee('Sirli tender nomi')
                ->set('recordType', 'tender')->set('recordId', (string) $tender->id)
                ->assertDontSee('Sirli tender nomi')->assertDontSee('Samarqand');
        }
    }

    public function test_courier_screens(): void
    {
        $own = Delivery::factory()->pending()->create(['assigned_user_id' => $this->courier->id, 'created_by' => $this->operator->id]);
        $other = Delivery::factory()->pending()->create();

        $this->actingAs($this->courier)->get(route('crm.tasks'))->assertOk()
            ->assertSee('data-courier-tasks-nav', false)->assertDontSee('crm-global-search', false)->assertDontSee(route('crm.orders'));
        $this->actingAs($this->courier)->get(route('crm.deliveries.show', $other))->assertNotFound();
        $page = $this->actingAs($this->courier)->get(route('crm.deliveries.show', $own))->assertOk()->assertSee('data-courier-tasks', false);
        $this->assertDoesNotMatchRegularExpression('/\d[\d\s]{3,}\s*soʻm/u', strip_tags($page->getContent()), 'no money on the courier delivery page');

        $section = Livewire::actingAs($this->courier)->test(RecordTasks::class, ['hostType' => 'delivery', 'hostId' => $own->id, 'mode' => 'courier'])
            ->call('openCreate')->assertSet('assigneeId', (string) $this->operator->id)->assertSet('recordId', (string) $own->id);
        $this->assertSame(['delivery'], $section->instance()->linkableTypes());
        $section->set('recordSearch', $other->number)->assertDontSee($other->number);
        $section->call('pickRecord', 'delivery', (string) $other->id)->assertSet('recordId', (string) $own->id);
        $section->set('taskTitle', 'Mijoz manzilda yoʻq')->set('dueDate', today()->addDay()->toDateString())->call('saveTask')->assertHasNoErrors();
        $task = Task::query()->sole();
        $this->assertSame([$this->operator->id, $this->courier->id, 'delivery'], [$task->assignee_id, $task->author_id, $task->taskable_type]);

        // Another courier's delivery page section shows nothing to this courier.
        Livewire::actingAs($this->courier)->test(RecordTasks::class, ['hostType' => 'delivery', 'hostId' => $other->id])->assertDontSee('data-add-task', false)->assertDontSee('data-action="add-task"', false);
    }

    public function test_the_order_editor_shows_what_it_saves_after_a_price_type_change(): void
    {
        [$tender] = $this->submittedTender();
        $order = $this->tenders()->won($tender, $this->salesManager);
        $dealer = PriceType::factory()->create(['name' => 'Diler']);
        ProductPrice::factory()->create(['product_id' => $this->printer->id, 'price_type_id' => $dealer->id, 'price' => 5_000_000]);
        ProductPrice::factory()->create(['product_id' => $this->toner->id, 'price_type_id' => $dealer->id, 'price' => 1_000_000]);

        $editor = Livewire::actingAs($this->admin)->test(OrderForm::class, ['order' => $order])
            ->call('addProduct', $this->toner->id)
            ->set('priceTypeId', $dealer->id);
        $editor->call('applyHeader', true);
        $editor->assertSet('lines.0.unit_price', '6900000')->call('save')->assertHasNoErrors();

        $items = $order->fresh()->items()->orderBy('line_no')->get();
        $this->assertSame(6_900_000.0, (float) $items[0]->unit_price);
        $this->assertSame((float) $editor->get('lines.1.unit_price'), (float) $items[1]->unit_price, 'the added line is saved as shown');
        $this->assertSame(1_000_000.0, (float) $items[1]->unit_price);
    }
}
