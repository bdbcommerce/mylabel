<?php

namespace App\Policies;

use App\Enums\InvestmentAgreementStatus;
use App\Models\InvestmentAgreement;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Investment agreements (S12b review G23, §2.1). Without investments.view every ability answers 404, so nothing
 * reveals that an agreement exists. investments.manage (finance, admin) creates and edits drafts, submits, renews,
 * uploads the scan, links contributions and tags POs; investments.approve (admin) activates, returns, amends the end
 * date, ends early and cancels. Nobody activates an agreement they created or submitted, unless they are the sole
 * admin (logged self_activated). Status checks here pick the buttons; InvestmentAgreementWorkflow re-checks them
 * under the row lock.
 */
class InvestmentAgreementPolicy
{
    /**
     * Statuses a renewal may be made from: the source's carry-over, tied principal and loss balance can still move
     * (§8.4). A closed chain is finished; a later agreement starts a new chain (§8.8).
     */
    public const RENEWABLE = [
        InvestmentAgreementStatus::Active, InvestmentAgreementStatus::Ended, InvestmentAgreementStatus::Settled,
        InvestmentAgreementStatus::RunOff,
    ];

    public function viewAny(User $user): bool
    {
        return $user->can('investments.view');
    }

    public function view(User $user, InvestmentAgreement $agreement): Response
    {
        return $user->can('investments.view') ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $this->allowIf($user, $user->can('investments.manage'));
    }

    /**
     * Change a draft that is not waiting for activation, or submit it.
     */
    public function update(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage') && $agreement->isDraft() && ! $agreement->isWaiting());
    }

    /**
     * Only a draft that was never submitted.
     */
    public function delete(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage') && $agreement->isDraft() && ! $agreement->wasSubmitted());
    }

    /**
     * Take a waiting draft back before the admin acts: its creator or submitter.
     */
    public function withdraw(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage') && $agreement->isWaiting() && self::isOwnedBy($user, $agreement));
    }

    /**
     * May decide at all: the Activate button shows (possibly disabled with the own-agreement reason), Return works.
     */
    public function decide(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve') && $agreement->isWaiting());
    }

    public function activate(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve') && $agreement->isWaiting()
            && (! self::isOwnedBy($user, $agreement) || PriceAgreementPolicy::isSoleAdmin($user)));
    }

    public function returnToDraft(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->decide($user, $agreement);
    }

    public function amendEndDate(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve') && $agreement->isActive());
    }

    public function endEarly(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve') && $agreement->isActive());
    }

    /**
     * Draft or active; the workflow also refuses once money, carry-over or a tagged receipt exists.
     */
    public function cancel(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve')
            && in_array($agreement->status, [InvestmentAgreementStatus::Draft, InvestmentAgreementStatus::Active], true));
    }

    public function renew(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage') && in_array($agreement->status, self::RENEWABLE, true));
    }

    /**
     * Upload or remove the scan of the signed paper.
     */
    public function manageScan(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage')
            && ! in_array($agreement->status, [InvestmentAgreementStatus::Cancelled, InvestmentAgreementStatus::Closed], true));
    }

    /**
     * Link or unlink an incoming 1C payment as a contribution (G9): while the agreement takes money in.
     */
    public function manageContributions(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage')
            && in_array($agreement->status, InvestmentAgreementStatus::acceptingContributions(), true));
    }

    /**
     * Tag a PO to the pool or remove the tag (G10): admin or finance, while the agreement is active.
     */
    public function tagPurchaseOrders(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage') && $agreement->isActive());
    }

    /**
     * Start (or open) a settlement: the period one once ended, run-off ones while in run-off (Part B).
     */
    public function startSettlement(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage')
            && in_array($agreement->status, [InvestmentAgreementStatus::Ended, InvestmentAgreementStatus::RunOff], true));
    }

    public function skipQuarter(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage') && $agreement->status === InvestmentAgreementStatus::RunOff);
    }

    public function moveCarryOver(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve') && $agreement->status === InvestmentAgreementStatus::RunOff);
    }

    public function endRunOff(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.approve') && $agreement->status === InvestmentAgreementStatus::RunOff);
    }

    /**
     * Payouts are requested once a settlement exists (settled, run-off, or a renewal's predecessor; G18); the caps decide.
     */
    public function requestPayout(User $user, InvestmentAgreement $agreement): Response
    {
        return $this->allowIf($user, $user->can('investments.manage')
            && in_array($agreement->status, [InvestmentAgreementStatus::Settled, InvestmentAgreementStatus::RunOff], true));
    }

    /**
     * The creator or the last submitter ("own agreement": neither may activate it).
     */
    public static function isOwnedBy(User $user, InvestmentAgreement $agreement): bool
    {
        return (int) $agreement->created_by === $user->id || (int) $agreement->submitted_by === $user->id;
    }

    /**
     * Users without investments.view get 404 for everything; others a plain 403 when the action isn't theirs.
     */
    private function allowIf(User $user, bool $allowed): Response
    {
        if (! $user->can('investments.view')) {
            return Response::denyAsNotFound();
        }

        return $allowed ? Response::allow() : Response::deny();
    }
}
