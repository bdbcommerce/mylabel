<?php

namespace Tests\Feature\Tenders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\TenderStatus;
use App\Models\Company;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tenders\TenderWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S15 tenders: create, header edits, offer linking (review §2.4), submit / back to preparing (§1.6), reopen,
 * reassign (Q-E, §2.4) and the new-offer entry for Part B.
 */
class TenderWorkflowTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
    }

    public function test_create_takes_the_clients_manager_else_the_creator_and_logs_preparing(): void
    {
        $tender = $this->newTender([], $this->admin);

        $this->assertSame(TenderStatus::Preparing, $tender->status);
        $this->assertSame($this->salesManager->id, $tender->manager_id);
        $this->assertSame($this->admin->id, $tender->created_by);
        $this->assertSame(148_500_000.0, (float) $tender->amount);
        $this->assertSame('preparing', $tender->statusHistory()->sole()->to_status);

        $unmanaged = Company::factory()->create(['price_type_id' => $this->priceType->id]);
        $this->assertSame($this->otherManager->id, $this->newTender(['company_id' => $unmanaged->id], $this->otherManager)->manager_id);

        // A client managed by someone without tenders (an operator) → the creator (Q-E).
        $operatorManaged = Company::factory()->managedBy($this->operator)->create(['price_type_id' => $this->priceType->id]);
        $this->assertSame($this->admin->id, $this->newTender(['company_id' => $operatorManaged->id], $this->admin)->manager_id);
    }

    public function test_create_refuses_an_inactive_client_and_requires_title_and_deadline_but_allows_a_past_deadline(): void
    {
        $blocked = Company::factory()->blocked()->managedBy($this->salesManager)->create();
        $this->assertRefused(fn () => $this->newTender(['company_id' => $blocked->id]));
        $this->assertRefused(fn () => $this->newTender(['title' => '  ']));
        $this->assertRefused(fn () => $this->newTender(['deadline_at' => null]));
        $this->assertRefused(fn () => $this->newTender(['amount' => '12,5']));
        $this->assertRefused(fn () => $this->newTender(['amount' => '-5']));

        $old = $this->newTender(['deadline_at' => now()->subDays(3)]);
        $this->assertTrue($old->deadline_at->isPast());
    }

    public function test_only_tenders_manage_creates(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->newTender([], $this->operator);
    }

    public function test_header_edit_logs_a_deadline_change_and_locks_the_client_once_an_offer_is_linked(): void
    {
        $tender = $this->newTender();
        $old = $tender->deadline_at->copy();

        $this->tenders()->update($tender, $this->salesManager, ['deadline_at' => now()->addDays(20)->setTime(10, 0), 'title' => 'Yangi nom']);
        $event = $tender->statusHistory()->where('event', DocumentHistoryEvent::DeadlineChanged)->sole();
        $this->assertSame($old->toIso8601String(), $event->meta['old']);
        $this->assertSame('Yangi nom', $tender->fresh()->title);

        // The client may change in preparing with no offer.
        $other = Company::factory()->managedBy($this->salesManager)->create(['price_type_id' => $this->priceType->id]);
        $this->tenders()->update($tender, $this->salesManager, ['company_id' => $other->id]);
        $this->assertSame($other->id, $tender->fresh()->company_id);

        $this->tenders()->linkOffer($tender->fresh(), $this->sentOfferFor(null, $other->id), $this->salesManager);
        $this->assertRefused(fn () => $this->tenders()->update($tender->fresh(), $this->salesManager, ['company_id' => $this->annualClient->id]));
    }

    public function test_a_final_tender_takes_only_the_portal_ref_and_notes(): void
    {
        [$tender] = $this->submittedTender();
        $this->tenders()->cancel($tender, $this->salesManager, 'Lot bekor qilindi');
        $tender = $tender->fresh();

        $this->tenders()->update($tender, $this->salesManager, ['portal_contract_ref' => 'UZEX-77', 'notes' => 'Arxiv', 'title' => $tender->title]);
        $this->assertSame('UZEX-77', $tender->fresh()->portal_contract_ref);

        $this->assertRefused(fn () => $this->tenders()->update($tender->fresh(), $this->salesManager, ['title' => 'Boshqa']));
        $this->assertRefused(fn () => $this->tenders()->update($tender->fresh(), $this->salesManager, ['deadline_at' => now()->addDay()]));
    }

    public function test_out_of_scope_managers_cannot_touch_a_tender(): void
    {
        $tender = $this->newTender();

        $this->expectException(AuthorizationException::class);
        $this->tenders()->update($tender, $this->otherManager, ['title' => 'x']);
    }

    public function test_linking_checks_client_status_archive_scope_and_one_offer_per_tender(): void
    {
        $tender = $this->newTender();

        $otherClientOffer = $this->sentOfferFor($this->otherManager, $this->perOrderClient->id);
        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender, $otherClientOffer, $this->admin));

        $accepted = $this->sentOfferFor();
        app(OfferWorkflow::class)->accept($accepted, $this->salesManager);
        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender, $accepted->fresh(), $this->salesManager));

        $archived = $this->draftOfferFor();
        $archived->forceFill(['archived_at' => now()])->save();
        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender, $archived, $this->salesManager));

        // An offer someone else made for this client, not visible to the sales manager.
        $foreign = $this->draftOfferFor($this->otherManager);
        $foreign->forceFill(['manager_id' => $this->otherManager->id])->save();
        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender, $foreign->fresh(), $this->salesManager));

        $offer = $this->draftOfferFor();
        $this->tenders()->linkOffer($tender, $offer, $this->salesManager);
        $this->assertSame($offer->id, $tender->fresh()->offer_id);
        $this->assertEquals(['offer' => $offer->number, 'offer_id' => $offer->id], $tender->statusHistory()->where('event', DocumentHistoryEvent::OfferLinked)->sole()->meta);

        $second = $this->newTender(['title' => 'Ikkinchi lot', 'external_ref' => '777']);
        $this->assertRefused(fn () => $this->tenders()->linkOffer($second, $offer->fresh(), $this->salesManager));
    }

    public function test_the_database_keeps_one_tender_per_offer(): void
    {
        $offer = $this->sentOfferFor();
        Tender::factory()->forOffer($offer)->create();

        $this->expectException(QueryException::class);
        Tender::factory()->forOffer($offer)->create();
    }

    public function test_preparing_replaces_and_unlinks_freely_and_leaves_the_old_offer(): void
    {
        [$tender, $old] = $this->tenderWithSentOffer();
        $new = $this->draftOfferFor();

        $this->tenders()->linkOffer($tender, $new, $this->salesManager);
        $this->assertSame(OfferStatus::Sent, $old->fresh()->status);
        $this->assertTrue($tender->statusHistory()->where('event', DocumentHistoryEvent::OfferUnlinked)->sole()->meta['replaced']);

        $this->tenders()->unlinkOffer($tender->fresh(), $this->salesManager);
        $this->assertNull($tender->fresh()->offer_id);
        $this->assertSame(OfferStatus::Draft, $new->fresh()->status);
    }

    public function test_unlink_and_replace_are_both_refused_while_the_offers_order_is_live(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();
        $order = app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA'));
        $message = __('tenders.errors.order_live', ['order' => $order->number]);

        $this->assertRefused(fn () => $this->tenders()->unlinkOffer($tender, $this->salesManager), $message);
        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender, $this->draftOfferFor(), $this->salesManager), $message);
        $this->assertSame($offer->id, $tender->fresh()->offer_id);

        // Once the order is cancelled the offer may go.
        app(OrderWorkflow::class)->cancel($order, $this->operator, 'Mijoz voz kechdi');
        $this->tenders()->unlinkOffer($tender->fresh(), $this->salesManager);
        $this->assertNull($tender->fresh()->offer_id);
    }

    public function test_submitted_replaces_only_with_a_reason_and_rejects_the_old_sent_offer(): void
    {
        [$tender, $old] = $this->submittedTender();
        $new = $this->sentOfferFor();

        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender, $new, $this->salesManager));
        $this->assertRefused(fn () => $this->tenders()->unlinkOffer($tender, $this->salesManager));

        $this->tenders()->linkOffer($tender, $new, $this->salesManager, 'Ikkinchi bosqich');
        $this->assertSame(OfferStatus::Rejected, $old->fresh()->status);
        $this->assertSame('Tenderda almashtirildi', $old->fresh()->statusHistory()->where('to_status', 'rejected')->sole()->comment);
        $this->assertSame('Ikkinchi bosqich', $tender->statusHistory()->where('event', DocumentHistoryEvent::OfferUnlinked)->sole()->comment);
        $this->assertSame($new->id, $tender->fresh()->offer_id);
    }

    public function test_a_final_tender_keeps_its_offer(): void
    {
        [$tender] = $this->submittedTender();
        $this->tenders()->cancel($tender, $this->salesManager, 'x');

        $this->assertRefused(fn () => $this->tenders()->linkOffer($tender->fresh(), $this->draftOfferFor(), $this->salesManager, 'r'));
    }

    public function test_submit_needs_a_sent_valid_offer_and_can_send_a_draft(): void
    {
        $tender = $this->newTender();
        $this->assertRefused(fn () => $this->tenders()->submit($tender, $this->salesManager), 'Avval taklifni bogʻlang.');

        $draft = $this->draftOfferFor();
        $this->tenders()->linkOffer($tender, $draft, $this->salesManager);
        $this->assertRefused(fn () => $this->tenders()->submit($tender->fresh(), $this->salesManager), 'Avval taklifni yuboring.');

        $this->tenders()->submit($tender->fresh(), $this->salesManager, sendDraft: true);
        $this->assertSame(OfferStatus::Sent, $draft->fresh()->status);
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);
        $this->assertFalse($tender->statusHistory()->where('to_status', 'submitted')->sole()->meta['after_deadline']);
    }

    public function test_submit_refuses_an_offer_past_its_validity_and_logs_after_deadline(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();
        $offer->forceFill(['valid_until' => today()->subDay()])->save();
        $this->assertRefused(fn () => $this->tenders()->submit($tender, $this->salesManager));

        $offer->forceFill(['valid_until' => today()->addDays(5)])->save();
        $tender->forceFill(['deadline_at' => now()->subHour()])->save();
        $this->tenders()->submit($tender->fresh(), $this->salesManager);
        $this->assertTrue($tender->statusHistory()->where('to_status', 'submitted')->sole()->meta['after_deadline']);
    }

    public function test_submit_warnings_never_block(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();
        $tender->forceFill(['amount' => 1000, 'deadline_at' => $offer->valid_until->copy()->addDays(3)])->save();

        $this->assertCount(2, TenderWorkflow::submitWarnings($tender->fresh(), $offer));
    }

    public function test_back_to_preparing_needs_a_reason_and_takes_a_new_deadline(): void
    {
        [$tender] = $this->submittedTender();
        $this->assertRefused(fn () => $this->tenders()->backToPreparing($tender, $this->salesManager, ' '));

        $this->tenders()->backToPreparing($tender, $this->salesManager, 'Portal qaytardi', now()->addDays(5)->setTime(12, 0));
        $tender = $tender->fresh();
        $this->assertSame(TenderStatus::Preparing, $tender->status);
        $this->assertSame('Portal qaytardi', $tender->statusHistory()->where('from_status', 'submitted')->where('to_status', 'preparing')->sole()->comment);
        $this->assertSame(1, $tender->statusHistory()->where('event', DocumentHistoryEvent::DeadlineChanged)->count());
    }

    public function test_only_an_admin_reopens_lost_and_cancelled_and_won_is_final(): void
    {
        [$lost] = $this->submittedTender();
        $this->tenders()->lose($lost, $this->salesManager, 'price');

        try {
            $this->tenders()->reopen($lost->fresh(), $this->salesManager, 'Apellyatsiya');
            $this->fail('A sales manager reopened a lost tender.');
        } catch (AuthorizationException) {
        }

        $this->tenders()->reopen($lost->fresh(), $this->admin, 'Apellyatsiya');
        $lost = $lost->fresh();
        $this->assertSame(TenderStatus::Submitted, $lost->status);
        $this->assertNull($lost->lost_reason);
        $this->assertSame(DocumentHistoryEvent::Reopened, $lost->statusHistory()->latest('id')->first()->event);

        $cancelled = $this->newTender(['external_ref' => '555']);
        $this->tenders()->cancel($cancelled, $this->salesManager, 'Bekor');
        $this->assertSame(TenderStatus::Preparing, $this->tenders()->reopen($cancelled->fresh(), $this->admin, 'Qayta ochildi')->status);
        $this->assertNull($cancelled->fresh()->cancel_reason);

        $this->assertRefused(fn () => $this->tenders()->reopen($this->newTender(['external_ref' => '9'])->forceFill(['status' => TenderStatus::Won]), $this->admin, 'x'));
    }

    public function test_reassign_is_admin_only_to_a_tenders_user_and_moves_a_draft_or_sent_offer(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();

        try {
            $this->tenders()->reassign($tender, $this->salesManager, $this->otherManager->id);
            $this->fail('A sales manager reassigned.');
        } catch (AuthorizationException) {
        }

        $this->assertRefused(fn () => $this->tenders()->reassign($tender, $this->admin, $this->operator->id));

        $this->tenders()->reassign($tender, $this->admin, $this->otherManager->id);
        $this->assertSame($this->otherManager->id, $tender->fresh()->manager_id);
        $this->assertSame($this->otherManager->id, $offer->fresh()->manager_id);
        $this->assertSame($this->salesManager->id, $offer->fresh()->created_by);
        $this->assertEquals(['old' => $this->salesManager->id, 'new' => $this->otherManager->id, 'tender_id' => $tender->id], $offer->statusHistory()->where('event', DocumentHistoryEvent::Reassigned)->sole()->meta);
        $this->assertSame($offer->number, $tender->statusHistory()->where('event', DocumentHistoryEvent::Reassigned)->sole()->meta['offer_moved']);

        // The creator still sees the tender (created_by), the new manager too.
        $this->assertTrue($tender->fresh()->isVisibleTo($this->salesManager));
        $this->assertTrue($tender->fresh()->isVisibleTo($this->otherManager));
    }

    public function test_reassign_never_moves_an_accepted_offer_and_refuses_a_user_without_a_staff_role(): void
    {
        [$tender, $offer] = $this->submittedTender();
        app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA'));

        $this->tenders()->reassign($tender, $this->admin, $this->otherManager->id);
        $this->assertSame($this->salesManager->id, $offer->fresh()->manager_id);
        $this->assertSame($this->salesManager->id, $offer->fresh()->order->manager_id);

        $gone = User::factory()->create();
        $gone->givePermissionTo('tenders.view');
        $this->assertRefused(fn () => $this->tenders()->reassign($tender->fresh(), $this->admin, $gone->id));
    }

    public function test_creating_an_offer_from_the_tender_links_the_new_draft(): void
    {
        $tender = $this->newTender();

        $offer = $this->tenders()->createOffer($tender, $this->salesManager, ['company_id' => $this->perOrderClient->id], [['product_id' => $this->toner->id, 'qty' => 3]]);

        $this->assertSame($this->annualClient->id, $offer->company_id);
        $this->assertSame($offer->id, $tender->fresh()->offer_id);
        $this->assertTrue($tender->statusHistory()->where('event', DocumentHistoryEvent::OfferLinked)->sole()->meta['created']);
        $this->assertRefused(fn () => $this->tenders()->createOffer($tender->fresh(), $this->salesManager, []));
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
}
