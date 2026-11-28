<?php

namespace App\Services\Tenders;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\TenderLostReason;
use App\Enums\TenderStatus;
use App\Models\Company;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of tenders (S15 Q1–Q4, review §1–§2, spec §3): preparing → submitted → won / lost / cancelled;
 * submitted → preparing (reason, optional new deadline); an admin reopens lost → submitted and cancelled → preparing;
 * won is final. Every command authorises the actor (TenderPolicy), runs in a transaction, locks the tender row first
 * and then the linked offer (the customer-link accept never locks the tender, so no deadlock), re-checks the status
 * inside the lock and writes one history row. The offer and order paths stay in OfferWorkflow / OrderWorkflow.
 * Nothing about tenders goes to 1C.
 */
class TenderWorkflow
{
    /** Header fields a final tender still takes (review §1.6). */
    public const FINAL_EDITABLE = ['portal_contract_ref', 'notes'];

    public function __construct(
        private StatusRecorder $history,
        private OfferWorkflow $offers,
        private TenderReminders $reminders,
    ) {}

    /**
     * A new tender in preparing for any active client; manager = the client's manager when they hold tenders.view
     * (spec Q-E), else the creator. A past deadline is allowed (the form warns).
     *
     * @param  array{company_id: int, title: string, platform?: ?string, external_ref?: ?string, deadline_at: mixed, amount?: mixed, notes?: ?string, portal_contract_ref?: ?string}  $data
     *
     * @throws TransitionNotAllowed
     */
    public function create(User $actor, array $data): Tender
    {
        Gate::forUser($actor)->authorize('create', Tender::class);

        return DB::transaction(function () use ($actor, $data): Tender {
            $company = $this->activeClient((int) ($data['company_id'] ?? 0));
            $fields = self::fields($data, requireAll: true);

            $tender = Tender::create([
                ...$fields,
                'company_id' => $company->id,
                'manager_id' => self::managerFor($company, $actor),
                'created_by' => $actor->id,
                'status' => TenderStatus::Preparing,
            ]);

            $this->history->record($tender, null, TenderStatus::Preparing, $actor);

            return $tender;
        });
    }

    /**
     * Edit the header. Preparing / submitted: title, platform, lot no., amount, deadline, notes, portal ref; the client
     * only in preparing with no offer linked. Final: portal ref and notes only. A deadline change re-plans the
     * reminders (markers of thresholds ahead again are cleared) and is logged deadline_changed {old, new}.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws TransitionNotAllowed
     */
    public function update(Tender $tender, User $actor, array $data): Tender
    {
        Gate::forUser($actor)->authorize('update', $tender);

        return DB::transaction(function () use ($tender, $actor, $data): Tender {
            $locked = $this->lock($tender);

            if ($locked->isFinal()) {
                $fields = self::fields(array_intersect_key($data, array_flip(self::FINAL_EDITABLE)));
                $other = self::fields(array_diff_key($data, array_flip([...self::FINAL_EDITABLE, 'company_id'])));

                foreach ($other as $column => $value) {
                    if (self::differs($locked->getAttribute($column), $value)) {
                        throw TransitionNotAllowed::on($column, __('tenders.errors.final'));
                    }
                }

                if (array_key_exists('company_id', $data) && (int) $data['company_id'] !== (int) $locked->company_id) {
                    throw TransitionNotAllowed::on('company_id', __('tenders.errors.final'));
                }

                $locked->update($fields);

                return $locked;
            }

            $fields = self::fields($data);

            if (array_key_exists('company_id', $data) && (int) $data['company_id'] !== (int) $locked->company_id) {
                if ($locked->offer_id !== null || $locked->status !== TenderStatus::Preparing) {
                    throw TransitionNotAllowed::on('company_id', __('tenders.errors.client_locked'));
                }

                $company = $this->activeClient((int) $data['company_id']);
                $old = $locked->company_id;
                $locked->forceFill(['company_id' => $company->id, 'manager_id' => self::managerFor($company, $actor)])->save();
                $this->history->event($locked, $locked->status, DocumentHistoryEvent::ClientChanged, $actor, null, null, ['old' => $old, 'new' => $company->id]);
            }

            $oldDeadline = $locked->deadline_at?->copy();
            $locked->fill($fields)->save();

            if (isset($fields['deadline_at']) && ! $oldDeadline?->equalTo($locked->deadline_at)) {
                $this->changedDeadline($locked, $actor, $oldDeadline);
            }

            return $locked;
        });
    }

    /**
     * Link $offer (review §2.4): same client, draft or sent, not archived, not deleted, open to the actor, not in another
     * tender. Preparing: link or replace freely (the old offer is left as is). Submitted: replace only, with a reason;
     * an old sent offer is rejected "Replaced in tender". Final: no change.
     *
     * @throws TransitionNotAllowed
     */
    public function linkOffer(Tender $tender, Offer $offer, User $actor, ?string $reason = null): Tender
    {
        Gate::forUser($actor)->authorize('workOffer', $tender);
        $reason = self::text($reason, 1000);

        return DB::transaction(function () use ($tender, $offer, $actor, $reason): Tender {
            $locked = $this->lock($tender, [TenderStatus::Preparing, TenderStatus::Submitted]);

            if ((string) $locked->offer_id === (string) $offer->getKey()) {
                throw new TransitionNotAllowed(__('tenders.errors.offer_already_linked'));
            }

            $old = $locked->offer_id === null ? null : $this->lockOffer($locked->offer_id);

            if ($locked->status === TenderStatus::Submitted) {
                if ($old === null) {
                    throw new TransitionNotAllowed(__('tenders.errors.replace_only'));
                }

                if ($reason === null) {
                    throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
                }
            }

            if ($old !== null) {
                $this->ensureOfferOpen($old, $actor);
                $this->ensureNoLiveOrder($old);
            }

            $new = $this->lockOffer($offer->getKey());
            $this->ensureLinkable($locked, $new, $actor);

            if ($old !== null) {
                if ($locked->status === TenderStatus::Submitted && $old->status === OfferStatus::Sent && ! $old->trashed()) {
                    $this->offers->reject($old, $actor, __('tenders.offer_comment.replaced'));
                }

                $this->history->event($locked, $locked->status, DocumentHistoryEvent::OfferUnlinked, $actor, $reason, null, ['offer' => $old->number, 'offer_id' => $old->id, 'replaced' => true]);
            }

            $locked->update(['offer_id' => $new->id]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::OfferLinked, $actor, null, null, ['offer' => $new->number, 'offer_id' => $new->id]);

            return $locked;
        });
    }

    /**
     * Unlink the offer (preparing only); the offer is left as it is.
     *
     * @throws TransitionNotAllowed
     */
    public function unlinkOffer(Tender $tender, User $actor): Tender
    {
        Gate::forUser($actor)->authorize('workOffer', $tender);

        return DB::transaction(function () use ($tender, $actor): Tender {
            $locked = $this->lock($tender, [TenderStatus::Preparing]);

            if ($locked->offer_id === null) {
                throw new TransitionNotAllowed(__('tenders.errors.no_offer'));
            }

            $old = $this->lockOffer($locked->offer_id);
            $this->ensureOfferOpen($old, $actor);
            // Same guard as replace: an offer that is already a live order stays (else unlink + link gets round it).
            $this->ensureNoLiveOrder($old);
            $locked->update(['offer_id' => null]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::OfferUnlinked, $actor, null, null, ['offer' => $old?->number, 'offer_id' => $old?->id]);

            return $locked;
        });
    }

    /**
     * "Tender uchun taklif yaratish" (spec §4.3, D35): the normal OfferWorkflow::create() for the tender's client, and the
     * new draft linked to the tender (logged offer_linked {created: true}). Preparing, no offer linked yet.
     *
     * @param  array<string, mixed>  $header  see OfferWorkflow::create(); company_id is the tender's
     * @param  list<array<string, mixed>>  $lines
     *
     * @throws TransitionNotAllowed
     */
    public function createOffer(Tender $tender, User $actor, array $header, array $lines = []): Offer
    {
        Gate::forUser($actor)->authorize('update', $tender);
        Gate::forUser($actor)->authorize('create', Offer::class);

        return DB::transaction(function () use ($tender, $actor, $header, $lines): Offer {
            $locked = $this->lock($tender, [TenderStatus::Preparing]);

            if ($locked->offer_id !== null) {
                throw new TransitionNotAllowed(__('tenders.errors.offer_linked_first_unlink'));
            }

            $offer = $this->offers->create($actor, [...$header, 'company_id' => $locked->company_id], $lines);
            $locked->update(['offer_id' => $offer->id]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::OfferLinked, $actor, null, null, ['offer' => $offer->number, 'offer_id' => $offer->id, 'created' => true]);

            return $offer;
        });
    }

    /**
     * preparing → submitted. The offer must be sent and valid today (or already accepted by the customer with a live
     * order). A draft is sent first when $sendDraft (normal OfferWorkflow::send guards, recipient optional). Past the
     * deadline it is allowed, meta after_deadline.
     *
     * @throws TransitionNotAllowed
     */
    public function submit(Tender $tender, User $actor, bool $sendDraft = false, ?int $recipientUserId = null): Tender
    {
        Gate::forUser($actor)->authorize('workOffer', $tender);

        return DB::transaction(function () use ($tender, $actor, $sendDraft, $recipientUserId): Tender {
            $locked = $this->lock($tender, [TenderStatus::Preparing]);

            if ($locked->offer_id === null) {
                throw new TransitionNotAllowed(__('tenders.errors.link_offer_first'));
            }

            $offer = $this->lockOffer($locked->offer_id);

            if ($offer === null || $offer->trashed()) {
                throw new TransitionNotAllowed(__('tenders.errors.link_offer_first'));
            }

            $this->ensureOfferOpen($offer, $actor);

            if ($offer->status === OfferStatus::Draft) {
                if (! $sendDraft) {
                    throw new TransitionNotAllowed(__('tenders.errors.send_offer_first'));
                }

                $response = Gate::forUser($actor)->inspect('send', $offer);

                if ($response->denied()) {
                    throw new TransitionNotAllowed($response->message() ?: __('tenders.errors.send_offer_first'));
                }

                $offer = $this->offers->send($offer, $actor, $recipientUserId);
            }

            $acceptedWithOrder = $offer->status === OfferStatus::Accepted && $this->liveOrderOf($offer) !== null;

            if (! $acceptedWithOrder) {
                if ($offer->status !== OfferStatus::Sent) {
                    throw new TransitionNotAllowed(__('tenders.errors.offer_not_sent', ['status' => $offer->status->label()]));
                }

                if ($offer->valid_until === null || $offer->valid_until->lt(today())) {
                    throw new TransitionNotAllowed(__('tenders.errors.offer_not_valid'));
                }
            }

            $afterDeadline = $locked->deadline_at->lt(now());
            $locked->update(['status' => TenderStatus::Submitted]);
            $this->history->record($locked, TenderStatus::Preparing, TenderStatus::Submitted, $actor, null, null, ['offer' => $offer->number, 'after_deadline' => $afterDeadline]);

            return $locked;
        });
    }

    /**
     * Warnings (never blocks) for the "Mark submitted" dialog: the offer's validity ends before the deadline, the
     * offer total is above the tender amount.
     *
     * @return list<string>
     */
    public static function submitWarnings(Tender $tender, Offer $offer): array
    {
        $warnings = [];

        if ($offer->valid_until !== null && $offer->valid_until->endOfDay()->lt($tender->deadline_at)) {
            $warnings[] = __('tenders.warnings.validity_before_deadline');
        }

        if ($tender->amount !== null && (float) $offer->total > (float) $tender->amount) {
            $warnings[] = __('tenders.warnings.total_above_amount');
        }

        return $warnings;
    }

    /**
     * submitted → preparing (a re-bid round, the portal returned it): reason required, optional new deadline (spec
     * D11). Reminders resume if the deadline is ahead.
     *
     * @throws TransitionNotAllowed
     */
    public function backToPreparing(Tender $tender, User $actor, string $reason, mixed $newDeadline = null): Tender
    {
        Gate::forUser($actor)->authorize('update', $tender);
        $reason = self::text($reason, 1000) ?? throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
        $deadline = blank($newDeadline) ? null : self::deadline($newDeadline);

        return DB::transaction(function () use ($tender, $actor, $reason, $deadline): Tender {
            $locked = $this->lock($tender, [TenderStatus::Submitted]);
            $locked->update(['status' => TenderStatus::Preparing]);
            $this->history->record($locked, TenderStatus::Submitted, TenderStatus::Preparing, $actor, $reason);

            if ($deadline !== null && ! $deadline->equalTo($locked->deadline_at)) {
                $old = $locked->deadline_at->copy();
                $locked->update(['deadline_at' => $deadline]);
                $this->changedDeadline($locked, $actor, $old);
            }

            return $locked;
        });
    }

    /**
     * submitted → won (review §1.3 table): a sent or expired offer is accepted through OfferWorkflow::acceptForTender()
     * and becomes one new order (won_after_expiry when its validity had passed); an offer already accepted keeps its
     * live order and the tender links to it. Refused: no offer / rejected / deleted ("Link an offer first"), a draft
     * ("Send the offer first"), an accepted offer whose order was cancelled, an inactive client when the order would be created, an actor who can't open
     * the offer. No credit check. Returns the order.
     *
     * @throws TransitionNotAllowed
     */
    public function won(Tender $tender, User $actor, ?string $portalContractRef = null): Order
    {
        Gate::forUser($actor)->authorize('workOffer', $tender);
        $portalContractRef = self::text($portalContractRef, 64);

        return DB::transaction(function () use ($tender, $actor, $portalContractRef): Order {
            $locked = $this->lock($tender, [TenderStatus::Submitted], wrongStatus: __('tenders.errors.submit_first'));
            $offer = $locked->offer_id === null ? null : $this->lockOffer($locked->offer_id);

            if ($offer === null || $offer->trashed() || $offer->status === OfferStatus::Rejected) {
                throw new TransitionNotAllowed(__('tenders.errors.link_offer_first'));
            }

            $this->ensureOfferOpen($offer, $actor);

            if ($offer->status === OfferStatus::Draft) {
                throw new TransitionNotAllowed(__('tenders.errors.send_offer_first'));
            }

            // The client check (blocked / archived / pending / rejected refused) applies only when Won creates the
            // order (acceptForTender → ensureClientActive). An order the customer already created is just linked:
            // no new document, so a block (S8: stops new documents only) doesn't refuse it.
            $wonAfterExpiry = false;

            if ($offer->status === OfferStatus::Accepted) {
                $order = Order::withTrashed()->where('offer_id', $offer->id)->first();

                if ($order === null || $order->trashed() || $order->status === OrderStatus::Cancelled) {
                    throw new TransitionNotAllowed(__('tenders.errors.order_cancelled', ['order' => $order?->number ?? '—']));
                }
            } else {
                $wonAfterExpiry = $offer->status === OfferStatus::Expired || ($offer->valid_until !== null && $offer->valid_until->lt(today()));
                $order = $this->offers->acceptForTender($offer, $actor, $locked);
            }

            $locked->update(['status' => TenderStatus::Won, 'portal_contract_ref' => $portalContractRef ?? $locked->portal_contract_ref]);
            $this->history->record($locked, TenderStatus::Submitted, TenderStatus::Won, $actor, null, null, [
                'offer' => $offer->number, 'order' => $order->number, 'order_id' => $order->id, 'won_after_expiry' => $wonAfterExpiry,
            ]);

            return $order;
        });
    }

    /**
     * preparing / submitted → lost (review §1.4): reason code (+ text for "other"; "deadline missed" only from
     * preparing), winner name + price optional. A sent offer is rejected "Tender lost: <reason>"; a draft, expired or
     * rejected one is left; an accepted offer whose order is live refuses; one whose order was cancelled is left
     * (meta order_cancelled).
     *
     * @throws TransitionNotAllowed
     */
    public function lose(Tender $tender, User $actor, TenderLostReason|string $reason, ?string $reasonText = null, ?string $winnerName = null, mixed $winnerPrice = null): Tender
    {
        Gate::forUser($actor)->authorize('workOffer', $tender);
        $code = $reason instanceof TenderLostReason ? $reason : (TenderLostReason::tryFrom($reason) ?? throw TransitionNotAllowed::on('lost_reason', __('tenders.errors.reason_required')));
        $reasonText = self::text($reasonText, 1000);

        if ($code === TenderLostReason::Other && $reasonText === null) {
            throw TransitionNotAllowed::on('lost_reason_text', __('tenders.errors.reason_text_required'));
        }

        $winnerName = self::text($winnerName, 255);
        $winnerPrice = self::wholeSum($winnerPrice, 'winner_price');

        return DB::transaction(function () use ($tender, $actor, $code, $reasonText, $winnerName, $winnerPrice): Tender {
            $locked = $this->lock($tender, [TenderStatus::Preparing, TenderStatus::Submitted]);

            if ($code === TenderLostReason::DeadlineMissed && $locked->status !== TenderStatus::Preparing) {
                throw TransitionNotAllowed::on('lost_reason', __('tenders.errors.deadline_missed_preparing'));
            }

            $label = $code === TenderLostReason::Other ? $reasonText : $code->label();
            $meta = $this->closeOffer($locked, $actor, __('tenders.offer_comment.lost', ['reason' => $label]));

            $from = $locked->status;
            $locked->update([
                'status' => TenderStatus::Lost, 'lost_reason' => $code, 'lost_reason_text' => $reasonText,
                'winner_name' => $winnerName, 'winner_price' => $winnerPrice,
            ]);
            $this->history->record($locked, $from, TenderStatus::Lost, $actor, $reasonText, null, [
                ...$meta, 'reason' => $code->value, 'winner_name' => $winnerName, 'winner_price' => $winnerPrice,
            ]);

            return $locked;
        });
    }

    /**
     * preparing / submitted → cancelled: a text reason; the same offer effect as lost.
     *
     * @throws TransitionNotAllowed
     */
    public function cancel(Tender $tender, User $actor, string $reason): Tender
    {
        Gate::forUser($actor)->authorize('workOffer', $tender);
        $reason = self::text($reason, 1000) ?? throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));

        return DB::transaction(function () use ($tender, $actor, $reason): Tender {
            $locked = $this->lock($tender, [TenderStatus::Preparing, TenderStatus::Submitted]);
            $meta = $this->closeOffer($locked, $actor, __('tenders.offer_comment.cancelled', ['reason' => $reason]));

            $from = $locked->status;
            $locked->update(['status' => TenderStatus::Cancelled, 'cancel_reason' => $reason]);
            $this->history->record($locked, $from, TenderStatus::Cancelled, $actor, $reason, null, $meta === [] ? null : $meta);

            return $locked;
        });
    }

    /**
     * Admin only (review §1.6): lost → submitted, cancelled → preparing, with a reason (an appeal; the winner refused).
     * The lost / cancel fields are cleared (the history keeps them). A rejected offer stays rejected: link a new one
     * before Won. Logged as the status row with event reopened.
     *
     * @throws TransitionNotAllowed
     */
    public function reopen(Tender $tender, User $actor, string $reason): Tender
    {
        Gate::forUser($actor)->authorize('reopen', $tender);
        $reason = self::text($reason, 1000) ?? throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));

        return DB::transaction(function () use ($tender, $actor, $reason): Tender {
            $locked = $this->lock($tender, [TenderStatus::Lost, TenderStatus::Cancelled]);
            $from = $locked->status;
            $to = $from === TenderStatus::Lost ? TenderStatus::Submitted : TenderStatus::Preparing;

            $locked->update([
                'status' => $to, 'lost_reason' => null, 'lost_reason_text' => null, 'winner_name' => null, 'winner_price' => null, 'cancel_reason' => null,
            ]);
            $this->history->record($locked, $from, $to, $actor, $reason, null, null, DocumentHistoryEvent::Reopened);

            return $locked;
        });
    }

    /**
     * Admin: a new manager (a staff user holding tenders.view, spec Q-E) while the tender is open. A linked draft or
     * sent offer moves with it (manager_id, logged on both); never an accepted offer, its order or created_by.
     *
     * @throws TransitionNotAllowed
     */
    public function reassign(Tender $tender, User $actor, int $managerId): Tender
    {
        Gate::forUser($actor)->authorize('reassign', $tender);

        return DB::transaction(function () use ($tender, $actor, $managerId): Tender {
            $locked = $this->lock($tender, [TenderStatus::Preparing, TenderStatus::Submitted]);
            $manager = self::reassignCandidates()->find($managerId);

            if ($manager === null || ! $manager->isStaff()) {
                throw TransitionNotAllowed::on('manager_id', __('tenders.errors.manager_not_allowed'));
            }

            if ((int) $locked->manager_id === $manager->id) {
                throw TransitionNotAllowed::on('manager_id', __('tenders.errors.same_manager'));
            }

            $old = $locked->manager_id;
            $offer = $locked->offer_id === null ? null : $this->lockOffer($locked->offer_id);
            $moved = null;

            if ($offer !== null && ! $offer->trashed() && in_array($offer->status, [OfferStatus::Draft, OfferStatus::Sent], true) && (int) $offer->manager_id !== $manager->id) {
                $offerOld = $offer->manager_id;
                $offer->update(['manager_id' => $manager->id]);
                $this->history->event($offer, $offer->status, DocumentHistoryEvent::Reassigned, $actor, null, null, ['old' => $offerOld, 'new' => $manager->id, 'tender_id' => $locked->id]);
                $moved = $offer->number;
            }

            $locked->update(['manager_id' => $manager->id]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::Reassigned, $actor, null, null, ['old' => $old, 'new' => $manager->id, 'offer_moved' => $moved]);

            return $locked;
        });
    }

    /**
     * Who may manage a tender: staff users holding tenders.view (sales managers, admins).
     *
     * @return Builder<User>
     */
    public static function reassignCandidates(): Builder
    {
        return User::query()->permission('tenders.view')->orderBy('name');
    }

    /**
     * The order that came from the tender's offer and is not cancelled, if any ("Mijoz qabul qildi" banner, review §2.11).
     */
    public function liveOrderOf(Offer $offer): ?Order
    {
        $order = Order::query()->where('offer_id', $offer->id)->first();

        return $order !== null && $order->status !== OrderStatus::Cancelled ? $order : null;
    }

    /**
     * Lost / cancelled: what happens to the linked offer (review §1.4). Returns history meta.
     *
     * @return array<string, mixed>
     *
     * @throws TransitionNotAllowed
     */
    private function closeOffer(Tender $tender, User $actor, string $comment): array
    {
        $offer = $tender->offer_id === null ? null : $this->lockOffer($tender->offer_id);

        if ($offer === null || $offer->trashed()) {
            return [];
        }

        $this->ensureOfferOpen($offer, $actor);
        $meta = ['offer' => $offer->number];

        if ($offer->status === OfferStatus::Sent) {
            $this->offers->reject($offer, $actor, $comment);

            return [...$meta, 'offer_rejected' => true];
        }

        if ($offer->status === OfferStatus::Accepted) {
            $order = Order::withTrashed()->where('offer_id', $offer->id)->first();

            if ($order !== null && ! $order->trashed() && $order->status !== OrderStatus::Cancelled) {
                throw new TransitionNotAllowed(__('tenders.errors.order_live', ['order' => $order->number]));
            }

            return [...$meta, 'order_cancelled' => $order?->number];
        }

        return $meta;
    }

    private function changedDeadline(Tender $tender, User $actor, ?Carbon $old): void
    {
        $this->reminders->replan($tender);
        $this->history->event($tender, $tender->status, DocumentHistoryEvent::DeadlineChanged, $actor, null, null, [
            'old' => $old?->toIso8601String(), 'new' => $tender->deadline_at->toIso8601String(),
        ]);
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function ensureLinkable(Tender $tender, ?Offer $offer, User $actor): void
    {
        if ($offer === null || $offer->trashed()) {
            throw new TransitionNotAllowed(__('crm.offers.errors.gone'));
        }

        if ((int) $offer->company_id !== (int) $tender->company_id) {
            throw new TransitionNotAllowed(__('tenders.errors.offer_other_client'));
        }

        if (! in_array($offer->status, [OfferStatus::Draft, OfferStatus::Sent], true)) {
            throw new TransitionNotAllowed(__('tenders.errors.offer_not_linkable', ['status' => $offer->status->label()]));
        }

        if ($offer->isArchived()) {
            throw new TransitionNotAllowed(__('crm.offers.errors.archived'));
        }

        $this->ensureOfferOpen($offer, $actor);

        if (Tender::withTrashed()->where('offer_id', $offer->id)->whereKeyNot($tender->id)->exists()) {
            throw new TransitionNotAllowed(__('tenders.errors.offer_in_other_tender'));
        }
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function ensureOfferOpen(?Offer $offer, User $actor): void
    {
        if ($offer !== null && ! $offer->isVisibleTo($actor)) {
            throw new TransitionNotAllowed(__('tenders.belongs_to', ['name' => $offer->manager?->name ?? $offer->creator?->name ?? '—']));
        }
    }

    /**
     * Replace / unlink is refused while the old offer is an order that is still live.
     *
     * @throws TransitionNotAllowed
     */
    private function ensureNoLiveOrder(?Offer $offer): void
    {
        if ($offer !== null && $offer->status === OfferStatus::Accepted && ($order = $this->liveOrderOf($offer)) !== null) {
            throw new TransitionNotAllowed(__('tenders.errors.order_live', ['order' => $order->number]));
        }
    }

    /**
     * Re-read the tender under a row lock; $statuses (when given) must hold there.
     *
     * @param  list<TenderStatus>|null  $statuses
     *
     * @throws TransitionNotAllowed
     */
    private function lock(Tender $tender, ?array $statuses = null, ?string $wrongStatus = null): Tender
    {
        $locked = Tender::query()->whereKey($tender->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('tenders.errors.changed'));
        }

        if ($statuses !== null && ! in_array($locked->status, $statuses, true)) {
            throw new TransitionNotAllowed($wrongStatus ?? __('crm.documents.errors.wrong_status', ['status' => $locked->status->label()]));
        }

        return $locked;
    }

    private function lockOffer(string $offerId): ?Offer
    {
        return Offer::withTrashed()->whereKey($offerId)->lockForUpdate()->first();
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function activeClient(int $companyId): Company
    {
        return Company::query()->activeClient()->find($companyId) ?? throw TransitionNotAllowed::on('company_id', __('crm.offers.errors.client_inactive'));
    }

    private static function managerFor(Company $company, User $actor): int
    {
        if ($company->manager_id !== null) {
            $manager = User::query()->find($company->manager_id);

            if ($manager !== null && $manager->isStaff() && $manager->can('tenders.view')) {
                return $manager->id;
            }
        }

        return $actor->id;
    }

    /**
     * The header columns in $data, normalised: title (required on create), platform, lot no. (≤ 64), deadline
     * (required on create), amount and portal ref (whole UZS / ≤ 64), notes.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws TransitionNotAllowed
     */
    private static function fields(array $data, bool $requireAll = false): array
    {
        $fields = [];

        if ($requireAll || array_key_exists('title', $data)) {
            $fields['title'] = self::text($data['title'] ?? null, 255) ?? throw TransitionNotAllowed::on('title', __('tenders.errors.title_required'));
        }

        foreach (['platform' => 255, 'external_ref' => 64, 'portal_contract_ref' => 64, 'notes' => 5000] as $column => $max) {
            if (array_key_exists($column, $data)) {
                $value = trim((string) $data[$column]);

                if (mb_strlen($value) > $max) {
                    throw TransitionNotAllowed::on($column, __('tenders.errors.too_long', ['max' => $max]));
                }

                $fields[$column] = $value === '' ? null : $value;
            }
        }

        if ($requireAll || array_key_exists('deadline_at', $data)) {
            $fields['deadline_at'] = self::deadline($data['deadline_at'] ?? null);
        }

        if (array_key_exists('amount', $data)) {
            $fields['amount'] = self::wholeSum($data['amount'], 'amount');
        }

        return $fields;
    }

    /**
     * @throws TransitionNotAllowed
     */
    private static function deadline(mixed $value): Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy()->setSecond(0);
        }

        if (blank($value)) {
            throw TransitionNotAllowed::on('deadline_at', __('tenders.errors.deadline_required'));
        }

        try {
            return Carbon::parse((string) $value, config('app.timezone'))->setSecond(0);
        } catch (Throwable) {
            throw TransitionNotAllowed::on('deadline_at', __('tenders.errors.deadline_invalid'));
        }
    }

    /**
     * A whole UZS sum: digits with optional spaces; empty = null; minus, decimals and letters refused.
     *
     * @throws TransitionNotAllowed
     */
    public static function wholeSum(mixed $value, string $field): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (is_float($value) && floor($value) === $value && $value >= 0) {
            return (int) $value;
        }

        $digits = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $value);

        if (! is_string($digits) || preg_match('/^\d{1,15}(\.0+)?$/', $digits) !== 1) {
            throw TransitionNotAllowed::on($field, __('tenders.errors.whole_sum'));
        }

        return (int) $digits;
    }

    private static function text(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function differs(mixed $current, mixed $new): bool
    {
        if ($current instanceof Carbon && $new instanceof Carbon) {
            return ! $current->equalTo($new);
        }

        if (is_numeric($current) || is_numeric($new)) {
            return (float) $current !== (float) $new || ($current === null) !== ($new === null);
        }

        return (string) $current !== (string) $new;
    }
}
