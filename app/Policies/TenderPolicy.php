<?php

namespace App\Policies;

use App\Models\Offer;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Tenders (S15 Q2, spec §1): admin + sales managers only. Tender::visibleTo() decides which records (manager or
 * creator, admin all); out of scope = 404 so the tender's existence doesn't leak. "Editor" = admin, or a sales manager
 * with tenders.manage and the tender in scope. Status guards here only pick the buttons; TenderWorkflow re-checks every
 * command under the tender → offer lock.
 */
class TenderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('tenders.view');
    }

    public function view(User $user, Tender $tender): Response
    {
        return $tender->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Any sales manager or admin may open a tender for any active client.
     */
    public function create(User $user): bool
    {
        return $user->can('tenders.manage');
    }

    /**
     * Edit the header, link / replace / unlink the offer, submit, back to preparing, won, lost, cancel, upload and
     * delete files (final tenders: only portal ref + notes, files read-only; TenderWorkflow enforces the details).
     */
    public function update(User $user, Tender $tender): Response
    {
        if (! $tender->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->can('tenders.manage') ? Response::allow() : Response::deny();
    }

    /**
     * Offer actions (submit, won, lost, cancel, replace) also need the linked offer open to the actor (review §2.5):
     * otherwise "The offer belongs to X; ask them or an admin".
     */
    public function workOffer(User $user, Tender $tender, ?Offer $offer = null): Response
    {
        $response = $this->update($user, $tender);

        if ($response->denied()) {
            return $response;
        }

        $offer ??= $tender->offer_id === null ? null : Offer::withTrashed()->find($tender->offer_id);

        if ($offer === null || $offer->isVisibleTo($user)) {
            return Response::allow();
        }

        return Response::deny(__('tenders.belongs_to', ['name' => $offer->manager?->name ?? $offer->creator?->name ?? '—']));
    }

    /**
     * Change the manager (admin, by policy; spec D8): only while the tender is still open.
     */
    public function reassign(User $user, Tender $tender): Response
    {
        if (! $tender->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->hasRole('admin')) {
            return Response::deny();
        }

        return $tender->isFinal() ? Response::deny(__('tenders.errors.final')) : Response::allow();
    }

    /**
     * Reopen a lost or cancelled tender (admin only, review §1.6). Won is final.
     */
    public function reopen(User $user, Tender $tender): Response
    {
        if (! $tender->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->hasRole('admin') && $user->can('tenders.manage') ? Response::allow() : Response::deny();
    }

    /**
     * Delete a file of a final tender: admin only, with a reason (review §1.7).
     */
    public function deleteFinalFile(User $user, Tender $tender): Response
    {
        return $this->reopen($user, $tender);
    }
}
