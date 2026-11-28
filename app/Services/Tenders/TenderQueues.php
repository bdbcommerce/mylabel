<?php

namespace App\Services\Tenders;

use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\TenderStatus;
use App\Models\Order;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Counts and chip filters for tenders (S15 Q4, review §1.8, spec D3/D4): the sidebar badge = tenders in preparing in the
 * viewer's scope with the deadline within 3 days or passed (amber when any passed); an admin also counts open tenders
 * whose manager holds no staff role ("Manager inactive"), once. "Customer accepted" is derived (the linked offer is
 * accepted with a live order while the tender is still preparing / submitted), never a column.
 */
class TenderQueues
{
    /**
     * @return array{count: int, overdue: bool}
     */
    public static function badge(User $user): array
    {
        if (! $user->can('tenders.view')) {
            return ['count' => 0, 'overdue' => false];
        }

        $query = Tender::query()->visibleTo($user)->where(function (Builder $query) use ($user): void {
            $query->where(fn (Builder $due) => self::dueSoonOrOverdue($due));

            if ($user->hasRole('admin')) {
                $query->orWhere(fn (Builder $inactive) => self::managerInactive($inactive));
            }
        });

        return [
            'count' => (clone $query)->count(),
            'overdue' => (clone $query)->where(fn (Builder $overdue) => self::overdue($overdue))->exists(),
        ];
    }

    /**
     * "Muddati yaqin": preparing, deadline ahead within crm.tenders.due_soon_hours.
     *
     * @param  Builder<Tender>  $query
     */
    public static function dueSoon(Builder $query): Builder
    {
        return $query->where('status', TenderStatus::Preparing)
            ->where('deadline_at', '>', now())
            ->where('deadline_at', '<=', now()->addHours(self::dueSoonHours()));
    }

    /**
     * "Muddati oʻtgan": still preparing with the deadline passed.
     *
     * @param  Builder<Tender>  $query
     */
    public static function overdue(Builder $query): Builder
    {
        return $query->where('status', TenderStatus::Preparing)->where('deadline_at', '<=', now());
    }

    /**
     * @param  Builder<Tender>  $query
     */
    public static function dueSoonOrOverdue(Builder $query): Builder
    {
        return $query->where('status', TenderStatus::Preparing)->where('deadline_at', '<=', now()->addHours(self::dueSoonHours()));
    }

    /**
     * Open tenders (preparing / submitted) whose manager is missing or holds no staff role (admin chip).
     *
     * @param  Builder<Tender>  $query
     */
    public static function managerInactive(Builder $query): Builder
    {
        return $query->whereIn('status', [TenderStatus::Preparing, TenderStatus::Submitted])
            ->where(fn (Builder $query) => $query->whereNull('manager_id')
                ->orWhereNotIn('manager_id', self::staffUserIds()));
    }

    /**
     * Open tenders whose offer the customer accepted through the link (review §2.11 banner / list flag).
     *
     * @param  Builder<Tender>  $query
     */
    public static function customerAccepted(Builder $query): Builder
    {
        return $query->whereIn('status', [TenderStatus::Preparing, TenderStatus::Submitted])
            ->whereHas('offer', fn (Builder $offer) => $offer->where('status', OfferStatus::Accepted))
            ->whereIn('offer_id', Order::query()->where('status', '!=', OrderStatus::Cancelled)->whereNotNull('offer_id')->select('offer_id'));
    }

    /**
     * The live order from the offer, when the customer accepted it while the tender is open; else null.
     */
    public static function acceptedOrder(Tender $tender): ?Order
    {
        if ($tender->isFinal() || $tender->offer_id === null) {
            return null;
        }

        $order = Order::query()->where('offer_id', $tender->offer_id)->first();

        return $order !== null && $order->status !== OrderStatus::Cancelled ? $order : null;
    }

    public static function isManagerInactive(Tender $tender): bool
    {
        return ! $tender->isFinal() && ($tender->manager === null || ! $tender->manager->isStaff());
    }

    /**
     * @return Builder<User>
     */
    public static function staffUserIds(): Builder
    {
        return User::query()->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', (array) config('crm.staff_roles', [])))->select('id');
    }

    private static function dueSoonHours(): int
    {
        return (int) config('crm.tenders.due_soon_hours', 72);
    }
}
