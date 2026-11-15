<?php

namespace App\Policies;

use App\Enums\PriceAgreementStatus;
use App\Models\PriceAgreement;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Price agreements (S8 spec §9.3). Everyone with price-agreements.view sees every agreement (unscoped, like the
 * clients they belong to). A draft is edited by its creator, its manager or an admin, while its client is in their
 * edit scope. price-agreements.activate (admin) activates, returns and cancels; the creator never activates their
 * own agreement, unless they are the only admin (recorded as "self-activated", S8 decision 3).
 */
class PriceAgreementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('price-agreements.view');
    }

    public function view(User $user, PriceAgreement $agreement): bool
    {
        return $user->can('price-agreements.view');
    }

    public function create(User $user): bool
    {
        return $user->can('price-agreements.manage');
    }

    /**
     * Change a draft that is not waiting (dates, note, lines), submit it or delete it.
     */
    public function update(User $user, PriceAgreement $agreement): bool
    {
        return $agreement->isDraft() && ! $agreement->isWaiting() && $this->isEditor($user, $agreement);
    }

    /**
     * "Edit" a draft waiting for activation (returns it to draft) or delete it.
     */
    public function reopen(User $user, PriceAgreement $agreement): bool
    {
        return $agreement->isWaiting() && $this->isEditor($user, $agreement);
    }

    public function delete(User $user, PriceAgreement $agreement): bool
    {
        return $agreement->isDraft() && $this->isEditor($user, $agreement);
    }

    /**
     * May activate at all (the button shows, possibly disabled with the creator rule's reason).
     */
    public function decide(User $user, PriceAgreement $agreement): bool
    {
        return $agreement->isWaiting() && $user->can('price-agreements.activate');
    }

    public function activate(User $user, PriceAgreement $agreement): bool
    {
        return $this->decide($user, $agreement) && (! self::isCreator($user, $agreement) || self::isSoleAdmin($user));
    }

    public function returnToDraft(User $user, PriceAgreement $agreement): bool
    {
        return $this->decide($user, $agreement);
    }

    public function cancel(User $user, PriceAgreement $agreement): bool
    {
        return $agreement->status === PriceAgreementStatus::Active && $user->can('price-agreements.activate');
    }

    /**
     * Copy to a new draft: anyone who may start an agreement for the client.
     */
    public function copy(User $user, PriceAgreement $agreement): bool
    {
        return ! $agreement->isDraft() && $agreement->company !== null && Gate::forUser($user)->allows('createAgreement', $agreement->company);
    }

    public static function isCreator(User $user, PriceAgreement $agreement): bool
    {
        return (int) $agreement->created_by === $user->id;
    }

    /**
     * The only user holding the admin role (decision 3: then self-activation is allowed and logged).
     */
    public static function isSoleAdmin(User $user): bool
    {
        return $user->hasRole('admin') && User::role('admin')->count() === 1;
    }

    private function isEditor(User $user, PriceAgreement $agreement): bool
    {
        if (! $user->can('price-agreements.manage') || $agreement->company === null) {
            return false;
        }

        $ownsIt = $user->hasRole('admin') || self::isCreator($user, $agreement) || (int) $agreement->manager_id === $user->id;

        return $ownsIt && Gate::forUser($user)->allows('update', $agreement->company);
    }
}
