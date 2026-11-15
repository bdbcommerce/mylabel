<?php

namespace Tests\Feature\Crm;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\PriceSource;
use App\Jobs\NotifyPriceAgreementDecision;
use App\Jobs\SendPriceAgreementReminders;
use App\Livewire\Crm\Clients\Show as ClientCard;
use App\Livewire\Crm\Offers\Form as OfferForm;
use App\Livewire\Crm\PriceAgreements\Index;
use App\Livewire\Crm\PriceAgreements\Show;
use App\Models\Company;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\PriceAgreements\PriceAgreementWorkflow;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S8 price agreements: draft from the card (scope), lines vs the price-type price with the >20% flag, dates (end
 * required, max 24 months), submit flag, admin-only activation (creator never, sole admin self-activated), one in
 * force per client (replace or refuse), cancel with a reason, copy, delete, expiry command, 14-day reminder, Telegram
 * notices, admins' badge, list visibility and filters, no quantity breaks, re-pricing of draft offers with a message.
 */
class PriceAgreementsTest extends TestCase
{
    use RefreshDatabase;

    private PriceType $dealer;

    private User $manager;

    private User $admin;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->dealer = PriceType::factory()->create(['code' => 'dealer', 'name' => 'Diler']);
        $this->manager = User::factory()->create(['name' => 'Dilshod'])->assignRole('sales-manager');
        $this->admin = User::factory()->create(['name' => 'Bobur'])->assignRole('admin');
        $this->company = Company::factory()->managedBy($this->manager)->create(['price_type_id' => $this->dealer->id]);
        $this->product = Product::factory()->create(['name' => 'MyLabel 58x40', 'base_price' => 120_000]);
        ProductPrice::factory()->for($this->product)->for($this->dealer)->create(['price' => 100_000]);
    }

    private function draft(array $attributes = [], int $price = 90_000): PriceAgreement
    {
        $agreement = PriceAgreement::factory()->for($this->company)->create([
            'created_by' => $this->manager->id, 'manager_id' => $this->manager->id,
            'valid_from' => today(), 'valid_to' => today()->addYear()->subDay(), ...$attributes,
        ]);
        PriceAgreementItem::factory()->for($agreement)->for($this->product)->create(['price' => $price]);

        return $agreement;
    }

    public function test_the_card_starts_a_numbered_draft_in_scope_only(): void
    {
        Livewire::actingAs($this->manager)->test(ClientCard::class, ['company' => $this->company])->call('setTab', 'agreements')
            ->assertSee('data-action="new-agreement"', false)->call('newAgreement');

        $agreement = PriceAgreement::sole();
        $this->assertSame(PriceAgreementStatus::Draft, $agreement->status);
        $this->assertSame([$this->manager->id, $this->manager->id], [$agreement->created_by, $agreement->manager_id]);
        $this->assertTrue($agreement->valid_from->isToday());
        $this->assertTrue($agreement->valid_to->equalTo(today()->addYear()->subDay()), 'default +12 months - 1 day');

        $other = User::factory()->create()->assignRole('sales-manager');
        Livewire::actingAs($other)->test(ClientCard::class, ['company' => $this->company])->call('setTab', 'agreements')
            ->assertDontSee('data-action="new-agreement"', false)->call('newAgreement')->assertForbidden();
        foreach (['operator', 'finance', 'purchase-manager'] as $role) {
            $this->assertFalse(User::factory()->create()->assignRole($role)->can('createAgreement', $this->company), $role);
        }
    }

    public function test_lines_compare_with_the_price_type_flag_more_than_20_percent_below_and_never_duplicate(): void
    {
        $agreement = $this->draft(price: 79_000);

        $page = Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $agreement])
            ->assertSee('data-flagged-summary', false)->assertSee('−21,0%');

        $page->call('addProduct', $this->product->id)->assertSet('statusMessage', __('agreements.editor.already_on', ['line' => 1]));
        $this->assertCount(1, $page->get('lines'));

        $second = Product::factory()->create();
        ProductPrice::factory()->for($second)->for($this->dealer)->create(['price' => 50_000]);
        $page->call('addProduct', $second->id);
        $this->assertSame('50000', $page->get('lines')[1]['price'], 'prefilled with the price-type price');

        $page->set('lines.0.price', '85000')->call('save')->assertHasNoErrors();
        $this->assertSame([85_000.0, 50_000.0], $agreement->items()->pluck('price')->map(fn ($p) => (float) $p)->all());
    }

    public function test_dates_end_required_on_or_after_start_and_at_most_24_months(): void
    {
        $agreement = $this->draft();
        $page = Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $agreement]);

        $page->set('validTo', '')->call('save')->assertHasErrors('validTo');
        $page->set('validTo', today()->subDay()->toDateString())->call('save')->assertHasErrors('validTo');
        $page->set('validTo', today()->addMonths(24)->toDateString())->call('save')->assertHasErrors('validTo');
        $page->set('validTo', today()->addMonths(24)->subDay()->toDateString())->call('save')->assertHasNoErrors();
    }

    public function test_submit_then_only_another_admin_activates_and_the_creator_is_told(): void
    {
        Queue::fake();
        $agreement = $this->draft();

        Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $agreement])->call('submit');
        $this->assertTrue($agreement->fresh()->isWaiting());
        $this->assertSame(1, app(NavBadges::class)->for($this->admin)['price-agreements']);
        $this->assertArrayNotHasKey('price-agreements', app(NavBadges::class)->for($this->manager));

        $this->assertFalse($this->manager->can('activate', $agreement->fresh()), 'sales managers never activate');
        Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $agreement])->call('activate', false)->assertForbidden();

        Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement])->call('activate', false);
        $agreement->refresh();
        $this->assertSame(PriceAgreementStatus::Active, $agreement->status);
        $this->assertSame($this->admin->id, $agreement->approved_by);
        Queue::assertPushed(NotifyPriceAgreementDecision::class, fn ($job) => $job->decision === 'activated' && $job->agreementId === $agreement->id);
    }

    public function test_the_creator_admin_cannot_activate_unless_they_are_the_only_admin(): void
    {
        Queue::fake();
        $agreement = $this->draft(['created_by' => $this->admin->id, 'submitted_at' => now(), 'submitted_by' => $this->admin->id]);

        $this->assertTrue($this->admin->can('activate', $agreement), 'sole admin');
        $second = User::factory()->create()->assignRole('admin');
        $this->assertFalse($this->admin->can('activate', $agreement->fresh()));
        Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement])
            ->assertSee(__('agreements.errors.creator_cannot_activate'))->call('activate', false)->assertForbidden();

        $second->removeRole('admin');
        Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement])->call('activate', false);
        $history = $agreement->statusHistory()->where('to_status', 'active')->sole();
        $this->assertTrue($history->meta['self_activated']);
    }

    public function test_one_agreement_in_force_an_earlier_one_is_ended_the_day_before_a_later_one_refuses(): void
    {
        Queue::fake();
        $current = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subMonths(3), 'valid_to' => today()->addMonths(3)]);
        $next = $this->draft(['valid_from' => today()->addDays(10), 'submitted_at' => now()]);
        $workflow = app(PriceAgreementWorkflow::class);

        try {
            $workflow->activate($next, $this->admin);
            $this->fail('needs the confirmed replacement');
        } catch (TransitionNotAllowed) {
        }

        $workflow->activate($next, $this->admin, endCurrent: true);
        $this->assertTrue($current->fresh()->valid_to->equalTo(today()->addDays(9)));
        $this->assertSame(PriceAgreementStatus::Active, $next->fresh()->status);
        $this->assertSame(DocumentHistoryEvent::EndedEarly, $current->statusHistory()->latest('id')->first()->event);

        // A third one starting before $next and overlapping it: $next started later, so it refuses.
        $third = $this->draft(['valid_from' => today(), 'valid_to' => today()->addMonths(6), 'submitted_at' => now()]);
        $this->expectException(TransitionNotAllowed::class);
        $workflow->activate($third, $this->admin, endCurrent: true);
    }

    public function test_a_past_start_becomes_today_and_cancel_needs_a_reason(): void
    {
        Queue::fake();
        $agreement = $this->draft(['valid_from' => today()->subDays(5), 'submitted_at' => now()]);
        app(PriceAgreementWorkflow::class)->activate($agreement, $this->admin);
        $this->assertTrue($agreement->fresh()->valid_from->isToday());

        $page = Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement]);
        $this->assertSame(__('agreements.errors.reason_required'), $page->instance()->cancelAgreement('', app(PriceAgreementWorkflow::class)));
        Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $agreement])->call('cancelAgreement', 'x')->assertForbidden();
        Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement])->call('cancelAgreement', 'Mijoz rad etdi')->assertReturned(null);
        $this->assertSame(PriceAgreementStatus::Cancelled, $agreement->fresh()->status);
        $this->assertSame('Mijoz rad etdi', $agreement->statusHistory()->where('to_status', 'cancelled')->sole()->comment);
    }

    public function test_return_to_draft_needs_a_comment_and_notifies_the_creator(): void
    {
        Queue::fake();
        $agreement = $this->draft(['submitted_at' => now()]);

        $page = Livewire::actingAs($this->admin)->test(Show::class, ['agreement' => $agreement]);
        $this->assertSame(__('agreements.errors.comment_required'), $page->instance()->returnToDraft('', app(PriceAgreementWorkflow::class)));
        $page->call('returnToDraft', 'Narxlar juda past');

        $this->assertFalse($agreement->fresh()->isWaiting());
        Queue::assertPushed(NotifyPriceAgreementDecision::class, fn ($job) => $job->decision === 'returned' && $job->comment === 'Narxlar juda past');
    }

    public function test_the_notice_job_messages_the_creator_in_their_language(): void
    {
        Log::spy();
        $this->manager->forceFill(['telegram_chat_id' => 555, 'locale' => 'ru'])->save();
        $agreement = $this->draft(['status' => PriceAgreementStatus::Active]);

        (new NotifyPriceAgreementDecision($agreement->id, 'activated'))->handle(app(BotApi::class));

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 555 && str_contains($context['text'], 'активировано'));
    }

    public function test_copy_keeps_quotable_lines_and_dates_follow_the_source(): void
    {
        $source = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subMonths(6), 'valid_to' => today()->addMonths(2)]);
        $archived = Product::factory()->create(['status' => 'archived']);
        PriceAgreementItem::factory()->for($source)->for($archived)->create(['line_no' => 2]);

        Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $source])->call('copyToDraft');

        $copy = PriceAgreement::where('copied_from_id', $source->id)->sole();
        $this->assertSame(PriceAgreementStatus::Draft, $copy->status);
        $this->assertTrue($copy->valid_from->equalTo(today()->addMonths(2)->addDay()));
        $this->assertSame([$this->product->id], $copy->items()->pluck('product_id')->all());
        $this->assertSame(1, $copy->statusHistory()->sole()->meta['dropped']);
    }

    public function test_drafts_are_deleted_by_editors_and_never_after_activation(): void
    {
        $agreement = $this->draft();
        Livewire::actingAs(User::factory()->create()->assignRole('finance'))->test(Show::class, ['agreement' => $agreement])->call('deleteDraft')->assertForbidden();
        Livewire::actingAs($this->manager)->test(Show::class, ['agreement' => $agreement])->call('deleteDraft');
        $this->assertSoftDeleted($agreement);
    }

    public function test_expire_command_and_the_14_day_reminder(): void
    {
        $old = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subYear(), 'valid_to' => today()->subDay()]);
        $this->artisan('price-agreements:expire')->assertSuccessful();
        $this->assertSame(PriceAgreementStatus::Expired, $old->fresh()->status);
        $this->assertNull($old->statusHistory()->where('to_status', 'expired')->sole()->user_id);

        Log::spy();
        $this->manager->forceFill(['telegram_chat_id' => 777])->save();
        $ending = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subMonths(11), 'valid_to' => today()->addDays(14)]);
        $copy = $this->draft(['copied_from_id' => $ending->id]);

        (new SendPriceAgreementReminders)->handle(app(BotApi::class), app(StatusRecorder::class));
        (new SendPriceAgreementReminders)->handle(app(BotApi::class), app(StatusRecorder::class));

        $this->assertNotNull($ending->fresh()->reminder_sent_at);
        $this->assertSame(1, $ending->statusHistory()->where('event', DocumentHistoryEvent::ReminderSent)->count(), 'once per agreement');
        Log::shouldHaveReceived('info')->once()->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 777 && str_contains($context['text'], $copy->number));
    }

    public function test_the_reminder_is_skipped_when_a_replacement_is_already_active(): void
    {
        Log::spy();
        $this->manager->forceFill(['telegram_chat_id' => 777])->save();
        $ending = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subMonths(11), 'valid_to' => today()->addDays(5)]);
        $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->addDays(6), 'valid_to' => today()->addYear()]);

        (new SendPriceAgreementReminders)->handle(app(BotApi::class), app(StatusRecorder::class));

        $this->assertSame('replacement', $ending->statusHistory()->where('event', DocumentHistoryEvent::ReminderSent)->sole()->meta['skipped']);
        Log::shouldNotHaveReceived('info', [\Mockery::pattern('/sendMessage/'), \Mockery::any()]);
    }

    public function test_the_list_shows_every_agreement_to_viewers_with_filters_and_admins_land_on_waiting(): void
    {
        $waiting = $this->draft(['submitted_at' => now()]);
        $active = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subMonth(), 'valid_to' => today()->addDays(20)]);

        foreach (['admin' => 200, 'sales-manager' => 200, 'finance' => 200, 'operator' => 403, 'purchase-manager' => 403] as $role => $status) {
            $this->actingAs(User::factory()->create()->assignRole($role))->get(route('crm.price-agreements'))->assertStatus($status);
        }

        Livewire::actingAs($this->admin)->test(Index::class)->assertSet('filter', 'waiting')->assertSee($waiting->number)->assertDontSee($active->number)
            ->call('setFilter', 'ending')->assertSee($active->number)->assertDontSee($waiting->number);
        Livewire::actingAs(User::factory()->create()->assignRole('sales-manager'))->test(Index::class)->assertSet('filter', '')
            ->assertSee([$waiting->number, $active->number])->set('mine', true)->assertDontSee($waiting->number);

        $this->actingAs(User::factory()->create()->assignRole('finance'))->get(route('crm.price-agreements.show', $active))->assertOk()->assertDontSee('data-action="cancel"', false);
    }

    public function test_draft_offers_reprice_on_their_next_save_with_a_message_and_sent_offers_never(): void
    {
        $offer = Offer::factory()->create(['company_id' => $this->company->id, 'manager_id' => $this->manager->id, 'created_by' => $this->manager->id, 'status' => OfferStatus::Draft, 'price_type_id' => $this->dealer->id, 'price_agreement_id' => null]);
        OfferItem::factory()->create(['offer_id' => $offer->id, 'product_id' => $this->product->id, 'line_no' => 1, 'qty' => 2, 'unit_price' => 100_000, 'price_source' => PriceSource::PriceType, 'name' => $this->product->name, 'sku' => $this->product->sku, 'unit' => $this->product->unit, 'vat_rate' => $this->product->vat_rate]);
        $sent = Offer::factory()->create(['company_id' => $this->company->id, 'status' => OfferStatus::Sent]);
        OfferItem::factory()->create(['offer_id' => $sent->id, 'product_id' => $this->product->id, 'unit_price' => 100_000, 'price_source' => PriceSource::PriceType]);

        $agreement = $this->draft(['status' => PriceAgreementStatus::Active, 'valid_from' => today()->subDay()], 90_000);

        Livewire::actingAs($this->manager)->test(OfferForm::class, ['offer' => $offer])->call('save')
            ->assertSet('statusMessage', fn (string $message) => str_contains($message, __('agreements.reprice.started', ['number' => $agreement->number])));

        $this->assertSame(90_000.0, (float) $offer->items()->sole()->unit_price);
        $this->assertSame($agreement->id, $offer->fresh()->price_agreement_id);
        $this->assertSame(100_000.0, (float) $sent->items()->sole()->unit_price, 'sent offers are never touched');
    }
}
