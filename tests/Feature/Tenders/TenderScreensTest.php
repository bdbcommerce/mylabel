<?php

namespace Tests\Feature\Tenders;

use App\Enums\OfferStatus;
use App\Enums\TenderStatus;
use App\Livewire\Crm\Offers\Create as OfferCreate;
use App\Livewire\Crm\Tenders\Concerns\TenderCommands;
use App\Livewire\Crm\Tenders\Form;
use App\Livewire\Crm\Tenders\Index;
use App\Livewire\Crm\Tenders\Show;
use App\Livewire\Crm\Tenders\TenderDialogs;
use App\Models\Order;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\OrderWorkflow;
use App\Services\Search\CrmSearch;
use App\Services\Tasks\TaskWorkflow;
use App\Services\Telegram\NavBadges;
use App\Services\Tenders\TenderFiles;
use App\Services\Tenders\TenderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S15 Part B: the tender screens (spec screens 2–8) per role — list, quick view, form, page, commands, files and the
 * "Tender uchun taklif yaratish" entry on the offer create step.
 */
class TenderScreensTest extends TestCase
{
    use RefreshDatabase;
    use TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
    }

    public function test_only_admin_and_sales_managers_reach_the_tender_screens(): void
    {
        $tender = $this->newTender();

        $this->actingAs($this->admin)->get(route('crm.tenders'))->assertOk()->assertSee('24111006234');
        $this->actingAs($this->salesManager)->get(route('crm.tenders'))->assertOk()->assertSee('24111006234');
        $this->actingAs($this->salesManager)->get(route('crm.tenders.show', $tender))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.tenders.create'))->assertOk();
        $this->actingAs($this->salesManager)->get(route('crm.tenders.edit', $tender))->assertOk();

        foreach ([$this->operator, $this->finance, $this->courier] as $user) {
            $this->actingAs($user)->get(route('crm.tenders'))->assertNotFound();
            $this->actingAs($user)->get(route('crm.tenders.show', $tender))->assertNotFound();
        }

        $technician = User::factory()->create()->assignRole('technical-service');
        $buyer = User::factory()->create()->assignRole('purchase-manager');
        $this->actingAs($technician)->get(route('crm.tenders'))->assertNotFound();
        $this->actingAs($buyer)->get(route('crm.tenders.show', $tender))->assertNotFound();
        $this->actingAs($this->operator)->get(route('crm.tenders.create'))->assertForbidden();
    }

    public function test_a_sales_manager_sees_only_tenders_in_scope(): void
    {
        $mine = $this->newTender();
        $other = $this->newTender(['company_id' => $this->perOrderClient->id, 'external_ref' => 'LOT-OTHER', 'title' => 'Boshqa tender'], $this->otherManager);

        Livewire::actingAs($this->salesManager)->test(Index::class)
            ->assertSee($mine->external_ref)->assertDontSee('LOT-OTHER');
        $this->actingAs($this->salesManager)->get(route('crm.tenders.show', $other))->assertNotFound();
        $this->actingAs($this->salesManager)->get(route('crm.tenders.edit', $other))->assertNotFound();

        Livewire::actingAs($this->admin)->test(Index::class)->assertSee(['24111006234', 'LOT-OTHER']);
    }

    public function test_list_chips_search_and_quick_view(): void
    {
        $soon = $this->newTender(['deadline_at' => now()->addHours(30), 'external_ref' => 'LOT-SOON']);
        $late = $this->newTender(['deadline_at' => now()->subHours(3), 'external_ref' => 'LOT-LATE', 'title' => 'Kechikkan']);
        $cancelled = $this->tenders()->cancel($this->newTender(['external_ref' => 'LOT-CX']), $this->salesManager, 'Qatnashmaymiz');

        Livewire::actingAs($this->salesManager)->test(Index::class)
            ->assertSee(['LOT-SOON', 'LOT-LATE', __('tenders_ui.chips.active')])->assertDontSee('LOT-CX')
            ->assertSee(__('tenders_ui.flags.overdue', ['ago' => '3 soat']))
            ->call('setFilter', 'due_soon')->assertSee('LOT-SOON')->assertDontSee('LOT-LATE')
            ->call('setFilter', 'overdue')->assertSee('LOT-LATE')->assertDontSee('LOT-SOON')
            ->call('setFilter', 'cancelled')->assertSee('LOT-CX')
            ->call('setFilter', 'manager_inactive')->assertSet('filter', 'active')
            ->call('setFilter', 'active')
            ->set('search', 'kechik')->assertSee('LOT-LATE')->assertDontSee('LOT-SOON')
            ->set('search', 'LOT-CX')->assertSee(__('tenders_ui.list.search_all'))
            ->call('setFilter', 'all')->assertSee('LOT-CX')
            ->set('search', '')
            ->call('openTender', (string) $soon->id)
            ->assertSee('data-quick-view', false)->assertSee(__('tenders_ui.page.open'))
            ->assertSee(__('tenders_ui.page.next_none'))
            ->call('closeTender')->assertDontSee('data-quick-view', false);

        $this->assertSame(TenderStatus::Cancelled, $cancelled->status);
    }

    public function test_admin_gets_the_manager_inactive_chip(): void
    {
        $tender = $this->newTender();
        $this->salesManager->syncRoles([]);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->call('setFilter', 'manager_inactive')->assertSet('filter', 'manager_inactive')
            ->assertSee($tender->external_ref)->assertSee(__('tenders_ui.list.manager_inactive_hint'))
            ->assertSee(__('tenders_ui.flags.manager_inactive'));
    }

    public function test_create_saves_a_preparing_tender_and_opens_its_page(): void
    {
        Livewire::actingAs($this->salesManager)->test(Form::class)
            ->call('save')
            ->assertHasErrors(['title', 'deadlineDate'])
            ->set('clientSearch', mb_substr($this->annualClient->legal_name, 0, 5))
            ->call('selectClient', $this->annualClient->id)
            ->set('title', 'Skanerlar')
            ->set('platform', 'xarid.uzex.uz')
            ->set('externalRef', 'LOT-NEW')
            ->set('deadlineDate', now()->addDays(5)->format('Y-m-d'))
            ->set('deadlineTime', '15:00')
            ->set('amount', '148 500 000,50')
            ->call('save')
            ->assertHasErrors('amount')
            ->set('amount', '148 500 000')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $tender = Tender::query()->where('external_ref', 'LOT-NEW')->firstOrFail();
        $this->assertSame(TenderStatus::Preparing, $tender->status);
        $this->assertSame($this->salesManager->id, (int) $tender->manager_id);
        $this->assertSame('148500000.00', (string) $tender->amount);
    }

    public function test_a_past_deadline_warns_but_does_not_block(): void
    {
        Livewire::actingAs($this->salesManager)->test(Form::class)
            ->call('selectClient', $this->annualClient->id)
            ->set('title', 'Eski tender')
            ->set('deadlineDate', now()->subDays(3)->format('Y-m-d'))
            ->set('deadlineTime', '12:00')
            ->assertSee('data-deadline-past', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tenders', ['title' => 'Eski tender']);
    }

    public function test_the_client_locks_once_an_offer_is_linked_and_a_final_tender_edits_only_ref_and_notes(): void
    {
        [$tender] = $this->tenderWithSentOffer();

        Livewire::actingAs($this->salesManager)->test(Form::class, ['tender' => $tender])
            ->assertSee(__('tenders_ui.form.client_locked'))
            ->call('changeClient')->assertSet('companyId', $this->annualClient->id)
            ->set('title', 'Yangi nom')->call('save')->assertHasNoErrors();
        $this->assertSame('Yangi nom', $tender->fresh()->title);

        $won = $this->tenders()->cancel($tender->fresh(), $this->salesManager, 'Bekor');
        Livewire::actingAs($this->salesManager)->test(Form::class, ['tender' => $won])
            ->assertSee(__('tenders_ui.form.final_notice'))
            ->assertDontSee('id="tn-title" type="text"', false)
            ->set('portalContractRef', '2611-0045712')->set('notes', 'Izoh')
            ->call('save')->assertHasNoErrors();
        $this->assertSame('2611-0045712', $won->fresh()->portal_contract_ref);
    }

    public function test_the_page_shows_blocked_commands_with_their_reason(): void
    {
        $tender = $this->newTender();

        Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])
            ->assertSee(__('tenders_ui.offer.none_title'))
            ->assertSee(__('tenders_ui.offer.create'))
            ->assertSee('aria-describedby="why-submit"', false)
            ->assertSee(__('tenders.errors.link_offer_first'))
            ->assertSee('aria-describedby="why-won"', false)
            ->assertSee(__('tenders.errors.submit_first'))
            ->assertSee(route('crm.offers.create', ['client' => $this->annualClient->id, 'tender' => $tender->id]));
    }

    public function test_submit_won_and_the_order_through_the_page(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();
        $page = Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender]);
        $stamp = TenderCommands::stampOf($tender->fresh());

        $this->assertSame(__('tenders.errors.changed'), $page->instance()->submitTender(app(TenderWorkflow::class), 'stale-stamp'));
        $this->assertSame(TenderStatus::Preparing, $tender->fresh()->status);
        $page->call('submitTender', $stamp);
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);

        $page->call('markWon', TenderCommands::stampOf($tender->fresh()), '2611-1');
        $tender->refresh();
        $this->assertSame(TenderStatus::Won, $tender->status);
        $this->assertSame('2611-1', $tender->portal_contract_ref);
        $this->assertSame(OfferStatus::Accepted, $offer->fresh()->status);
        $order = Order::query()->where('offer_id', $offer->id)->firstOrFail();

        $page->assertSee(__('tenders_ui.page.open_order', ['order' => $order->number]))->assertSee(__('tenders_ui.page.final_hint'));
    }

    public function test_a_stale_dialog_saves_nothing(): void
    {
        [$tender] = $this->tenderWithSentOffer();
        $stamp = TenderCommands::stampOf($tender);
        $this->tenders()->update($tender, $this->salesManager, ['deadline_at' => now()->addDays(20)->setTime(10, 0)]);

        $result = Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])->instance()->submitTender(app(TenderWorkflow::class), $stamp);

        $this->assertSame(__('tenders.errors.changed'), $result);
        $this->assertSame(TenderStatus::Preparing, $tender->fresh()->status);
    }

    public function test_lost_cancel_back_and_admin_reopen(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $component = Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender]);
        $show = $component->instance();
        $workflow = app(TenderWorkflow::class);

        $this->assertSame(__('tenders.errors.reason_text_required'), $show->markLost($workflow, TenderCommands::stampOf($tender->fresh()), 'other', ''));
        $this->assertNull($show->markLost($workflow, TenderCommands::stampOf($tender->fresh()), 'price', '', 'Office Tech', '139 900 000'));
        $this->assertSame(TenderStatus::Lost, $tender->fresh()->status);
        $this->assertSame(OfferStatus::Rejected, $offer->fresh()->status);

        $component->assertDontSee(__('tenders_ui.commands.reopen'));
        $admin = Livewire::actingAs($this->admin)->test(Show::class, ['tender' => $tender->fresh()])->assertSee(__('tenders_ui.commands.reopen'));
        $this->assertNull($admin->instance()->reopenTender($workflow, TenderCommands::stampOf($tender->fresh()), 'Shikoyat qabul qilindi'));
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);

        $this->assertNull($admin->instance()->backToPreparing($workflow, TenderCommands::stampOf($tender->fresh()), 'Qayta savdo', now()->addDays(4)->format('Y-m-d'), '12:00'));
        $this->assertSame(TenderStatus::Preparing, $tender->fresh()->status);
        $this->assertNull($admin->instance()->cancelTender($workflow, TenderCommands::stampOf($tender->fresh()), 'Bekor'));
        $this->assertSame(TenderStatus::Cancelled, $tender->fresh()->status);
    }

    public function test_link_replace_unlink_and_reassign(): void
    {
        $tender = $this->newTender();
        $draft = $this->draftOfferFor();
        $workflow = app(TenderWorkflow::class);
        $show = Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])->instance();

        $this->assertSame(__('tenders_ui.dialogs.link_required'), $show->linkTenderOffer($workflow, TenderCommands::stampOf($tender->fresh()), ''));
        $this->assertNull($show->linkTenderOffer($workflow, TenderCommands::stampOf($tender->fresh()), (string) $draft->id));
        $this->assertSame((string) $draft->id, (string) $tender->fresh()->offer_id);
        $this->assertNull($show->unlinkTenderOffer($workflow, TenderCommands::stampOf($tender->fresh())));
        $this->assertNull($tender->fresh()->offer_id);

        $this->assertNotNull($show->reassignTender($workflow, TenderCommands::stampOf($tender->fresh()), (string) $this->otherManager->id));
        $this->assertSame($this->salesManager->id, (int) $tender->fresh()->manager_id);
        $admin = Livewire::actingAs($this->admin)->test(Show::class, ['tender' => $tender->fresh()])->assertSee(__('tenders_ui.reassign.button'));
        $this->assertNull($admin->instance()->reassignTender($workflow, TenderCommands::stampOf($tender->fresh()), (string) $this->otherManager->id));
        $this->assertSame($this->otherManager->id, (int) $tender->fresh()->manager_id);
    }

    public function test_an_offer_the_viewer_cannot_open_shows_as_plain_text_without_amount(): void
    {
        // A tender the sales manager created for another manager's client; that manager's offer, linked by an admin.
        $offer = $this->sentOfferFor($this->otherManager, $this->perOrderClient->id);
        $tender = $this->tenders()->linkOffer($this->newTender(['company_id' => $this->perOrderClient->id]), $offer, $this->admin);

        Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])
            ->assertSee('data-offer-cannot-open', false)
            ->assertSee($offer->number)
            ->assertDontSee(number_format((float) $offer->total, 0, ',', ' '))
            ->assertSee(__('tenders.belongs_to', ['name' => $this->otherManager->name]));
    }

    public function test_files_upload_partial_success_download_and_delete(): void
    {
        Storage::fake('local');
        $tender = $this->newTender();
        $page = Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender]);

        $page->set('newFile', UploadedFile::fake()->createWithContent('texnik.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"))
            ->call('storeUploadedFile')->assertReturned(null);
        $page->set('newFile', UploadedFile::fake()->create('video.mp4', 10, 'video/mp4'))
            ->call('storeUploadedFile')->assertReturned(__('tenders.errors.file_type'));
        $page->call('filesUploaded', 1)->assertSee('texnik.pdf')->assertSee(trans_choice('tenders_ui.flash.files_added', 1, ['n' => 1]));

        $file = $tender->attachments()->firstOrFail();
        $this->actingAs($this->salesManager)->get(route('crm.tenders.files.show', [$tender, $file]))->assertOk();
        $this->actingAs($this->operator)->get(route('crm.tenders.files.show', [$tender, $file]))->assertNotFound();

        $this->assertSame(1, $tender->attachments()->count());
        $this->actingAs($this->salesManager);
        $this->assertNull($page->instance()->deleteTenderFile(app(TenderFiles::class), $file->id));
        $this->assertSame(0, $tender->attachments()->count());
    }

    public function test_the_file_button_is_disabled_at_the_limit(): void
    {
        config(['crm.tenders.files.max_files' => 1]);
        Storage::fake('local');
        $tender = $this->newTender();
        app(TenderFiles::class)->upload($tender, UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF"), $this->salesManager);

        Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])
            ->assertSee('aria-describedby="tender-files-full"', false)
            ->assertSee(__('tenders_ui.files.limit', ['max' => 1]));
    }

    public function test_create_offer_for_a_tender_links_the_new_draft(): void
    {
        $tender = $this->newTender();

        $component = Livewire::withQueryParams(['client' => $this->annualClient->id, 'tender' => $tender->id])
            ->actingAs($this->salesManager)->test(OfferCreate::class)
            ->assertSet('companyId', $this->annualClient->id)
            ->assertSet('tenderId', $tender->id)
            ->assertSee('data-tender-banner', false)
            ->call('changeClient')->assertSet('companyId', $this->annualClient->id);

        $component->call('continueToLines')->assertHasNoErrors();
        $tender->refresh();
        $this->assertNotNull($tender->offer_id);
        $this->actingAs($this->salesManager)->get(route('crm.offers.edit', $tender->offer_id))->assertOk()->assertSee('data-tender-banner', false);

        Livewire::withQueryParams(['tender' => $this->newTender(['company_id' => $this->perOrderClient->id], $this->otherManager)->id])
            ->actingAs($this->salesManager)->test(OfferCreate::class)->assertStatus(404);
    }

    public function test_offer_page_shows_the_tender_and_no_create_order(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();

        $this->actingAs($this->salesManager)->get(route('crm.offers.show', $offer))->assertOk()
            ->assertSee('data-tender-link', false)->assertSee(__('tenders_ui.offer_page.open'))
            ->assertSee(__('tenders_ui.offer_page.hint'))
            ->assertDontSee('data-action="create-order"', false);

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertOk()
            ->assertSee('data-tender-plain', false)->assertDontSee('data-tender-link', false)
            ->assertSee(__('tenders_ui.offer_page.hint_no_access', ['key' => 'Lot 24111006234 · xarid.uzex.uz']))
            ->assertDontSee($tender->title)
            ->assertDontSee('data-action="create-order"', false);
    }

    public function test_order_page_tender_row_links_only_in_scope(): void
    {
        [$tender] = $this->submittedTender();
        $order = $this->tenders()->won($tender, $this->salesManager, '2611-0045712');
        app(OrderWorkflow::class)->accept($order->fresh(), $this->salesManager);

        $this->actingAs($this->salesManager)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee('data-tender-link', false)->assertSee(__('tenders_ui.offer_page.order_portal_ref', ['ref' => '2611-0045712']));
        $this->actingAs($this->finance)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee('data-tender-plain', false)->assertDontSee('data-tender-link', false)->assertDontSee($tender->title);
    }

    public function test_top_bar_search_has_a_tenders_group_with_the_exact_lot_first(): void
    {
        $this->newTender(['external_ref' => '24111006234']);
        $this->newTender(['external_ref' => '24111006234-B', 'title' => 'Ikkinchi lot']);
        $search = app(CrmSearch::class);

        $groups = $search->search($this->salesManager, '24111006234');
        $this->assertSame('tenders', $groups[0]['key']);
        $this->assertTrue($groups[0]['rows'][0]['exact']);
        $this->assertStringStartsWith('24111006234 · ', $groups[0]['rows'][0]['title']);

        $this->assertNotContains('tenders', $search->groupsFor($this->operator));
        $this->assertSame([], collect($search->search($this->otherManager, '24111006234'))->where('key', 'tenders')->all());
    }

    public function test_sidebar_has_tenders_last_in_sales_with_an_amber_badge_when_overdue(): void
    {
        $this->newTender(['deadline_at' => now()->subHour()]);

        $badges = app(NavBadges::class)->for($this->salesManager);
        $this->assertSame(1, $badges['tenders']);
        $this->assertSame(1, $badges['tenders:warn']);
        $this->assertSame('tenders', collect(config('crm.groups.sales'))->last());

        $this->actingAs($this->salesManager)->get(route('crm.tenders'))->assertSee('data-nav-badge="tenders"', false)->assertSee('data-nav-badge-warn', false);
        $this->actingAs($this->operator)->get(route('crm.tasks'))->assertDontSee(route('crm.tenders'), false);
    }

    public function test_tender_page_renders_in_every_state(): void
    {
        [$tender] = $this->tenderWithSentOffer();
        $this->actingAs($this->salesManager)->get(route('crm.tenders.show', $tender))->assertOk()
            ->assertSee('data-phone-next', false)->assertSee('crm-tender-panel-open', false)->assertSee('data-record-tasks="tender:'.$tender->id.'"', false);

        $tender = $this->tenders()->submit($tender, $this->salesManager);
        $this->actingAs($this->salesManager)->get(route('crm.tenders.show', $tender))->assertOk()->assertSee(__('tenders_ui.commands.won'));

        $this->tenders()->won($tender->fresh(), $this->salesManager);
        $this->actingAs($this->salesManager)->get(route('crm.tenders.show', $tender))->assertOk()->assertSee(__('tenders_ui.page.final_hint'));
        $this->actingAs($this->admin)->get(route('crm.tenders.show', $tender))->assertOk();
    }

    /**
     * QA Minor: a "new" order made by Won opens in the editor, which shows the Tender row too (link only in scope).
     */
    public function test_order_editor_shows_the_tender_row(): void
    {
        [$tender] = $this->submittedTender();
        $order = $this->tenders()->won($tender, $this->salesManager, '2611-0045712');

        Livewire::actingAs($this->salesManager)->test(\App\Livewire\Crm\Orders\Form::class, ['order' => $order])
            ->assertSee('data-tender-link', false)->assertSee(__('tenders_ui.offer_page.order_portal_ref', ['ref' => '2611-0045712']));
        Livewire::actingAs($this->operator)->test(\App\Livewire\Crm\Orders\Form::class, ['order' => $order])
            ->assertSee('data-tender-plain', false)->assertDontSee('data-tender-link', false)->assertDontSee($tender->title);
    }

    /**
     * QA: the count chip focuses the section's own toggle (not itself); the task sheet's trap follows the dialog.
     */
    public function test_chip_targets_the_section_toggle_and_the_sheet_trap_is_reactive(): void
    {
        $chip = file_get_contents(resource_path('views/components/crm/tasks-count.blade.php'));
        $this->assertStringContainsString('section.doc-section h2 button[aria-controls=doc-section-tasks]', $chip);

        $sheet = file_get_contents(resource_path('views/livewire/crm/tasks/partials/task-sheet.blade.php'));
        $this->assertStringContainsString('x-trap.inert.noscroll="! $store.confirm.open && ! dialogOpen"', $sheet);
        $this->assertStringContainsString('x-on:crm-task-dialog.window', $sheet);
        $this->assertStringContainsString('x-on:keydown.escape.stop', $sheet);
        $this->assertStringNotContainsString('x-trap.inert.noscroll="! $store.confirm.open && ! document.querySelector', $sheet);

        $dialog = file_get_contents(resource_path('views/livewire/crm/tasks/partials/task-dialog.blade.php'));
        $this->assertStringContainsString("destroy() { window.dispatchEvent(new CustomEvent('crm-task-dialog', { detail: { open: false } })); }", $dialog);
    }

    /**
     * Design review M3: the quick view's open-task count is pluralised, never the raw ru plural string.
     */
    public function test_quick_view_task_count_is_pluralised_in_ru(): void
    {
        $tender = $this->newTender();
        foreach ([1, 2] as $i) {
            app(TaskWorkflow::class)->create($this->salesManager, ['title' => "Vazifa {$i}", 'due_date' => now()->addDays(3)->toDateString(), 'record_type' => 'tender', 'record_id' => $tender->id]);
        }
        $this->salesManager->update(['locale' => 'ru']);
        app()->setLocale('ru');

        Livewire::actingAs($this->salesManager)->test(Index::class)->call('openTender', (string) $tender->id)
            ->assertSee('2 открыты')->assertDontSee('[2,4]')->assertDontSee('{1}');
    }

    /**
     * Design review m6: ru plurals are the plain three-form strings, so Laravel's ru rule also covers 21, 22, 25.
     */
    public function test_ru_plurals_follow_the_russian_rule_past_twenty(): void
    {
        app()->setLocale('ru');

        $this->assertSame('21 позиция', trans_choice('tenders_ui.offer.lines', 21, ['n' => 21]));
        $this->assertSame('22 позиции', trans_choice('tenders_ui.offer.lines', 22, ['n' => 22]));
        $this->assertSame('просрочено на 21 день', trans_choice('tasks_ui.due.days_overdue', 21, ['n' => 21]));
        $this->assertSame('25 открытых задач', trans_choice('tasks_ui.count.open', 25, ['n' => 25]));
        $this->assertStringStartsWith('21 тендер:', trans_choice('crm.nav.badge.tenders', 21, ['count' => 21]));

        foreach (['tenders_ui', 'tasks_ui'] as $file) {
            $this->assertStringNotContainsString('[2,4]', file_get_contents(lang_path("ru/{$file}.php")));
        }
    }

    /**
     * Design review m7: the failed-uploads line has no count (it was always singular).
     */
    public function test_failed_uploads_line_has_no_count(): void
    {
        $tender = $this->newTender();

        foreach (['uz', 'ru', 'en'] as $locale) {
            $this->assertStringNotContainsString(':n', __('tenders_ui.files.some_failed', [], $locale));
            $this->assertStringNotContainsString('|', __('tenders_ui.files.some_failed', [], $locale));
        }

        Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])
            ->assertSee('data-files-failed', false)->assertSee(Js::from(__('tenders_ui.files.some_failed'))->toHtml(), false);
    }

    /**
     * Design review m8: the uz "total above" warning names the currency once.
     */
    public function test_submit_warning_names_the_currency_once(): void
    {
        app()->setLocale('uz');
        $tender = $this->newTender(['amount' => '1 000']);
        $offer = $this->sentOfferFor();

        $warnings = TenderDialogs::submitWarnings($tender, $offer);

        $this->assertNotEmpty($warnings);
        $this->assertStringNotContainsString('soʻm soʻm', implode(' ', $warnings));
    }

    /**
     * Design review m3: with nothing to link, Link is blocked with the reason instead of an empty dialog.
     */
    public function test_link_is_blocked_with_a_reason_when_nothing_can_be_linked(): void
    {
        $tender = $this->newTender();

        Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender])
            ->assertSee('data-link-refusal', false)
            ->assertSee(__('tenders_ui.dialogs.link_none'))
            ->assertSee('aria-describedby="why-link"', false);

        $this->draftOfferFor();
        Livewire::actingAs($this->salesManager)->test(Show::class, ['tender' => $tender->fresh()])
            ->assertDontSee('data-link-refusal', false);
    }

    /**
     * Design review m11: an admin's tenders / tasks badges name their two parts.
     */
    public function test_admin_badges_name_their_parts(): void
    {
        $this->newTender(['deadline_at' => now()->addHours(5)]);
        app(TaskWorkflow::class)->create($this->admin, ['title' => 'Bugun', 'due_date' => now()->toDateString(), 'due_time' => now()->addHour()->format('H:i')]);

        $badges = app(NavBadges::class)->for($this->admin);

        $this->assertSame(__('tenders_ui.badge_parts', ['due' => 1, 'inactive' => 0]), $badges['tenders:parts']);
        $this->assertSame(__('tasks_ui.badge_parts', ['due' => 1, 'inactive' => 0]), $badges['tasks:parts']);
        $this->assertArrayNotHasKey('tenders:parts', app(NavBadges::class)->for($this->salesManager));
    }
}
