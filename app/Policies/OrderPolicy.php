<?php

namespace App\Policies;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\OrderWorkflow;
use Illuminate\Auth\Access\Response;

/**
 * Permissions decide which actions; Order::visibleTo() decides which records (out of scope = 404). Admin and
 * operator see every order, a sales-manager only their own (manager or author), finance every order but only to
 * view and print. Status checks here only pick the buttons: OrderWorkflow re-checks them under a row lock.
 */
class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('orders.view');
    }

    public function view(User $user, Order $order): Response
    {
        return $order->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Any staff member with orders.manage may create an order for any active client (a sales-manager too).
     */
    public function create(User $user): bool
    {
        return $user->can('orders.manage');
    }

    /**
     * Header and lines are edited only while new.
     */
    public function update(User $user, Order $order): Response
    {
        return $this->allowed($user, $order, 'orders.manage', [OrderStatus::New]);
    }

    public function accept(User $user, Order $order): Response
    {
        return $this->allowed($user, $order, 'orders.manage', [OrderStatus::New]);
    }

    /**
     * "Accept anyway" over the client's credit block (S11 review §7, D4): admin and finance (no new permission; finance
     * has no orders.manage, so this is their only accept), on a new order in scope. The order's creator or manager
     * may not override their own block, except a sole admin (logged as self_override). Whether the order is actually
     * blocked is checked under lock by OrderWorkflow::acceptOverCredit.
     */
    public function acceptOverCredit(User $user, Order $order): Response
    {
        if (! $order->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->hasAnyRole(['admin', 'finance'])) {
            return Response::deny();
        }

        if ($order->status !== OrderStatus::New) {
            return Response::deny(__('crm.documents.errors.wrong_status', ['status' => $order->status->label()]));
        }

        if (OrderWorkflow::isSelfOverride($order, $user) && ! OrderWorkflow::isSoleAdmin($user)) {
            return Response::deny(__('credit.override.d4'));
        }

        return Response::allow();
    }

    /**
     * "Reduce quantity" / "Close remaining" on an accepted order (S10 decision 9): admin, operator and sales managers
     * on orders in their scope (orders.manage).
     */
    public function reduceLines(User $user, Order $order): Response
    {
        return $this->allowed($user, $order, 'orders.manage', [OrderStatus::Accepted]);
    }

    /**
     * "Mark as completed": only an accepted order with no goods lines (services / SaaS only, S10 decision 8), by
     * deliveries.manage or orders.manage within the order's scope. Orders with goods finish through deliveries.
     */
    public function complete(User $user, Order $order): Response
    {
        if (! $order->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('orders.manage') && ! $user->can('deliveries.manage')) {
            return Response::deny();
        }

        if ($order->status !== OrderStatus::Accepted) {
            return Response::deny(__('crm.documents.errors.wrong_status', ['status' => $order->status->label()]));
        }

        return $order->isServiceOnly() ? Response::allow() : Response::deny(__('orders.errors.has_goods'));
    }

    /**
     * New or accepted; a delivery or client invoice blocks it (shown as the disabled button's reason, re-checked
     * by the workflow).
     */
    public function cancel(User $user, Order $order): Response
    {
        return $this->allowed($user, $order, 'orders.cancel', [OrderStatus::New, OrderStatus::Accepted]);
    }

    /**
     * @param  list<OrderStatus>  $statuses
     */
    private function allowed(User $user, Order $order, string $permission, array $statuses): Response
    {
        if (! $order->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can($permission)) {
            return Response::deny();
        }

        return in_array($order->status, $statuses, true)
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $order->status->label()]));
    }
}
