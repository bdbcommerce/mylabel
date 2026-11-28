<?php

namespace App\Policies;

use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use Illuminate\Auth\Access\Response;

/**
 * Permissions decide which actions; Offer::visibleTo() decides which records. An offer outside the
 * user's scope is reported as not found (404), so its existence doesn't leak. Status checks here only
 * pick the buttons to show: OfferWorkflow re-checks them under a row lock.
 */
class OfferPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('offers.view');
    }

    public function view(User $user, Offer $offer): Response
    {
        return $offer->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Any staff member with offers.manage may quote any active client (a sales-manager too).
     */
    public function create(User $user): bool
    {
        return $user->can('offers.manage');
    }

    public function update(User $user, Offer $offer): Response
    {
        return $this->manageActiveDraft($user, $offer);
    }

    public function delete(User $user, Offer $offer): Response
    {
        return $this->manage($user, $offer, OfferStatus::Draft);
    }

    public function send(User $user, Offer $offer): Response
    {
        return $this->manageActiveDraft($user, $offer);
    }

    /**
     * Bring an archived draft back to the normal list.
     */
    public function unarchive(User $user, Offer $offer): Response
    {
        $response = $this->manage($user, $offer, OfferStatus::Draft);

        if ($response->denied() || $offer->isArchived()) {
            return $response;
        }

        return Response::deny(__('crm.offers.errors.not_archived'));
    }

    public function accept(User $user, Offer $offer): Response
    {
        if ($offer->isOverdue()) {
            return Response::deny(__('crm.offers.errors.expired_on', ['date' => OfferDocument::sentenceDate($offer->valid_until)]));
        }

        $response = $this->manage($user, $offer, OfferStatus::Sent);

        // S15 Q-A: a tender's offer becomes an order only through the tender's Won (or the customer link).
        if ($response->allowed() && $offer->isLinkedToTender()) {
            return Response::deny(__('tenders.errors.offer_in_tender'));
        }

        return $response;
    }

    /**
     * Generate, regenerate, tick or untick the customer link: drafts (prepared ahead, live once sent) and sent offers.
     */
    public function manageLink(User $user, Offer $offer): Response
    {
        if ($offer->status === OfferStatus::Draft) {
            return $this->manageActiveDraft($user, $offer);
        }

        return $this->manage($user, $offer, OfferStatus::Sent);
    }

    public function reject(User $user, Offer $offer): Response
    {
        return $this->manage($user, $offer, OfferStatus::Sent);
    }

    /**
     * Archived drafts are view/restore/delete only: restore one before editing or sending it.
     */
    private function manageActiveDraft(User $user, Offer $offer): Response
    {
        $response = $this->manage($user, $offer, OfferStatus::Draft);

        if ($response->denied() || ! $offer->isArchived()) {
            return $response;
        }

        return Response::deny(__('crm.offers.errors.archived'));
    }

    private function manage(User $user, Offer $offer, OfferStatus $requiredStatus): Response
    {
        if (! $offer->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('offers.manage')) {
            return Response::deny();
        }

        return $offer->status === $requiredStatus
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $offer->status->label()]));
    }
}
