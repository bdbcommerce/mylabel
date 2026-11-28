<?php

namespace Tests\Feature\Tenders;

use App\Enums\CompanyStatus;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\TenderLostReason;
use App\Enums\TenderStatus;
use App\Models\Order;
use App\Models\Tender;
use App\Services\Documents\CustomerAcceptance;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tenders\TenderQueues;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Won (review §1.3 outcome table), Lost / Cancelled (§1.4 table), the tender-path accept (§1.3 A) and the staff
 * "Create order" ban on tender offers (spec Q-A).
 */
class TenderOutcomeTest extends TestCase
{
    use RefreshDatabase, TenderFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenders();
        Queue::fake();
    }

    public function test_won_accepts_a_sent_offer_into_one_new_order(): void
    {
        [$tender, $offer] = $this->submittedTender();

        $order = $this->tenders()->won($tender, $this->salesManager, 'UZEX-2026-1');

        $this->assertSame(TenderStatus::Won, $tender->fresh()->status);
        $this->assertSame('UZEX-2026-1', $tender->fresh()->portal_contract_ref);
        $this->assertSame(OfferStatus::Accepted, $offer->fresh()->status);
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertSame($offer->id, $order->offer_id);
        $this->assertSame(1, Order::count());
        $acceptance = $offer->statusHistory()->where('to_status', 'accepted')->sole();
        $this->assertEquals(['tender_id' => $tender->id, 'won_after_expiry' => false], $acceptance->meta);
        $this->assertFalse($tender->statusHistory()->where('to_status', 'won')->sole()->meta['won_after_expiry']);
    }

    public function test_won_is_allowed_after_expiry_on_the_tender_path_only(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $offer->forceFill(['valid_until' => today()->subDays(3)])->save();
        app(OfferWorkflow::class)->expire($offer);
        $this->assertSame(OfferStatus::Expired, $offer->fresh()->status);

        $order = $this->tenders()->won($tender, $this->salesManager);

        $acceptance = $offer->statusHistory()->where('to_status', 'accepted')->sole();
        $this->assertSame('expired', $acceptance->from_status);
        $this->assertTrue($acceptance->meta['won_after_expiry']);
        $this->assertTrue($tender->statusHistory()->where('to_status', 'won')->sole()->meta['won_after_expiry']);
        $this->assertSame($offer->id, $order->offer_id);
    }

    public function test_customer_and_staff_paths_still_refuse_a_sent_offer_past_its_validity(): void
    {
        $offer = $this->sentOfferFor();
        $offer->forceFill(['valid_until' => today()->subDay()])->save();

        $this->assertRefused(fn () => app(OfferWorkflow::class)->accept($offer, $this->salesManager));
        $this->assertRefused(fn () => app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA')));
    }

    public function test_won_from_a_sent_offer_past_validity_before_the_expiry_job_counts_as_after_expiry(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $offer->forceFill(['valid_until' => today()->subDay()])->save();

        $this->tenders()->won($tender, $this->salesManager);

        $this->assertTrue($offer->statusHistory()->where('to_status', 'accepted')->sole()->meta['won_after_expiry']);
    }

    public function test_won_links_an_order_the_customer_already_created(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $order = app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA'));

        // The customer link leaves the tender's status alone; the tender shows "customer accepted".
        $this->assertSame(TenderStatus::Submitted, $tender->fresh()->status);
        $this->assertTrue(TenderQueues::acceptedOrder($tender->fresh())->is($order));
        $this->assertSame(1, TenderQueues::customerAccepted(Tender::query())->count());

        $won = $this->tenders()->won($tender, $this->salesManager);
        $this->assertTrue($won->is($order));
        $this->assertSame(1, Order::count());
    }

    public function test_won_refusals_follow_the_outcome_table(): void
    {
        // Preparing → "submit first".
        [$preparing] = $this->tenderWithSentOffer();
        $this->assertRefused(fn () => $this->tenders()->won($preparing, $this->salesManager), 'Avval tenderni topshirilgan deb belgilang.');

        // No offer (unlinked after a back-to-preparing round would need submit again; set it directly).
        [$noOffer] = $this->submittedTender();
        $noOffer->forceFill(['offer_id' => null])->save();
        $this->assertRefused(fn () => $this->tenders()->won($noOffer->fresh(), $this->salesManager), 'Avval taklifni bogʻlang.');

        // Rejected by hand (§2.12).
        [$rejected, $rejectedOffer] = $this->submittedTender();
        app(OfferWorkflow::class)->reject($rejectedOffer, $this->salesManager);
        $this->assertRefused(fn () => $this->tenders()->won($rejected, $this->salesManager), 'Avval taklifni bogʻlang.');

        // A draft.
        [$draftTender, $draftOffer] = $this->submittedTender();
        $draftOffer->forceFill(['status' => OfferStatus::Draft])->save();
        $this->assertRefused(fn () => $this->tenders()->won($draftTender, $this->salesManager), 'Avval taklifni yuboring.');

        // Accepted, order cancelled.
        [$cancelledTender, $cancelledOffer] = $this->submittedTender();
        $order = app(OfferWorkflow::class)->acceptByCustomer($cancelledOffer, $cancelledOffer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA'));
        app(OrderWorkflow::class)->cancel($order, $this->operator, 'Mijoz voz kechdi');
        $this->assertRefused(fn () => $this->tenders()->won($cancelledTender, $this->salesManager));
        $this->assertSame(TenderStatus::Submitted, $cancelledTender->fresh()->status);

        // Client blocked.
        [$blockedTender] = $this->submittedTender();
        $this->annualClient->forceFill(['status' => CompanyStatus::Blocked])->save();
        $this->assertRefused(fn () => $this->tenders()->won($blockedTender, $this->salesManager));
        $this->assertSame(OfferStatus::Sent, $blockedTender->offer->fresh()->status);
    }

    public function test_won_links_the_customers_live_order_also_for_a_blocked_client_but_never_creates_one_for_it(): void
    {
        [$accepted, $acceptedOffer] = $this->submittedTender();
        $order = app(OfferWorkflow::class)->acceptByCustomer($acceptedOffer, $acceptedOffer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA'));
        [$sent, $sentOffer] = $this->submittedTender();

        $this->annualClient->forceFill(['status' => CompanyStatus::Blocked])->save();

        // Already an order: Won only links it, no new document (S8 block stops new documents only).
        $this->assertTrue($this->tenders()->won($accepted, $this->salesManager)->is($order));
        $this->assertSame(TenderStatus::Won, $accepted->fresh()->status);

        // Won would have to create the order: refused.
        $this->assertRefused(fn () => $this->tenders()->won($sent, $this->salesManager), __('crm.offers.errors.client_inactive'));
        $this->assertSame(OfferStatus::Sent, $sentOffer->fresh()->status);
        $this->assertSame(TenderStatus::Submitted, $sent->fresh()->status);
        $this->assertSame(1, Order::count());
    }

    public function test_won_is_refused_for_an_editor_who_cannot_open_the_offer(): void
    {
        [$tender, $offer] = $this->submittedTender();
        // The offer moved to another manager by hand (not through the tender's reassign), the tender stays.
        $offer->forceFill(['manager_id' => $this->otherManager->id, 'created_by' => $this->otherManager->id])->save();

        $this->assertFalse(Gate::forUser($this->salesManager)->allows('workOffer', $tender));
        $this->expectException(AuthorizationException::class);
        $this->tenders()->won($tender, $this->salesManager);
    }

    public function test_staff_create_order_is_refused_for_everyone_on_a_tender_offer(): void
    {
        [, $offer] = $this->submittedTender();

        foreach ([$this->admin, $this->salesManager, $this->operator] as $user) {
            $this->assertTrue(Gate::forUser($user)->denies('accept', $offer), $user->name);
            $this->assertRefused(fn () => app(OfferWorkflow::class)->accept($offer, $user), 'Bu taklif tenderga bogʻlangan: buyurtma tender sahifasida «Yutildi» orqali yaratiladi.');
        }

        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);

        // An offer outside any tender still works.
        $free = $this->sentOfferFor();
        $this->assertTrue(Gate::forUser($this->operator)->allows('accept', $free));
    }

    public function test_lost_rejects_a_sent_offer_and_records_reason_and_winner(): void
    {
        [$tender, $offer] = $this->submittedTender();

        $this->assertRefused(fn () => $this->tenders()->lose($tender, $this->salesManager, TenderLostReason::DeadlineMissed));
        $this->assertRefused(fn () => $this->tenders()->lose($tender, $this->salesManager, TenderLostReason::Other));
        $this->assertRefused(fn () => $this->tenders()->lose($tender, $this->salesManager, 'price', null, 'X', '1,5'));

        $this->tenders()->lose($tender, $this->salesManager, TenderLostReason::Price, null, 'Etiketka Servis', '16 400 000');

        $tender = $tender->fresh();
        $this->assertSame(TenderStatus::Lost, $tender->status);
        $this->assertSame(TenderLostReason::Price, $tender->lost_reason);
        $this->assertSame(16_400_000.0, (float) $tender->winner_price);
        $this->assertSame(OfferStatus::Rejected, $offer->fresh()->status);
        $this->assertSame('Tender yutqazildi: Narx', $offer->statusHistory()->where('to_status', 'rejected')->sole()->comment);
    }

    public function test_deadline_missed_only_from_preparing_and_a_draft_offer_stays_draft(): void
    {
        $tender = $this->newTender();
        $draft = $this->draftOfferFor();
        $this->tenders()->linkOffer($tender, $draft, $this->salesManager);

        $this->tenders()->lose($tender->fresh(), $this->salesManager, TenderLostReason::DeadlineMissed);

        $this->assertSame(TenderStatus::Lost, $tender->fresh()->status);
        $this->assertSame(OfferStatus::Draft, $draft->fresh()->status);
    }

    public function test_lost_and_cancelled_are_refused_while_the_offers_order_is_live_and_allowed_once_it_is_cancelled(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $order = app(OfferWorkflow::class)->acceptByCustomer($offer, $offer->public_code, new CustomerAcceptance('Ali', '998901234567', '1.1.1.1', 'UA'));

        $this->assertRefused(fn () => $this->tenders()->lose($tender, $this->salesManager, 'price'));
        $this->assertRefused(fn () => $this->tenders()->cancel($tender, $this->salesManager, 'x'));

        app(OrderWorkflow::class)->cancel($order, $this->operator, 'Mijoz voz kechdi');
        $this->tenders()->cancel($tender, $this->salesManager, 'Lot bekor qilindi');

        $this->assertSame(TenderStatus::Cancelled, $tender->fresh()->status);
        $this->assertSame('Lot bekor qilindi', $tender->fresh()->cancel_reason);
        $this->assertSame(OfferStatus::Accepted, $offer->fresh()->status);
        $this->assertSame($order->number, $tender->statusHistory()->where('to_status', 'cancelled')->sole()->meta['order_cancelled']);
    }

    public function test_cancel_needs_a_reason_and_rejects_a_sent_offer(): void
    {
        [$tender, $offer] = $this->tenderWithSentOffer();
        $this->assertRefused(fn () => $this->tenders()->cancel($tender, $this->salesManager, ''));

        $this->tenders()->cancel($tender, $this->salesManager, 'Byudjet yoʻq');
        $this->assertSame('Tender bekor qilindi: Byudjet yoʻq', $offer->statusHistory()->where('to_status', 'rejected')->sole()->comment);
    }

    public function test_an_expired_offer_is_left_as_is_on_lost(): void
    {
        [$tender, $offer] = $this->submittedTender();
        $offer->forceFill(['valid_until' => today()->subDay()])->save();
        app(OfferWorkflow::class)->expire($offer);

        $this->tenders()->lose($tender, $this->salesManager, 'documents');
        $this->assertSame(OfferStatus::Expired, $offer->fresh()->status);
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
