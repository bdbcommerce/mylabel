<?php

namespace App\Policies;

use App\Enums\DeliveryMethod;
use App\Enums\DeliveryStatus;
use App\Enums\OrderStatus;
use App\Models\Attachment;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\User;
use App\Services\Documents\Quantity;
use Illuminate\Auth\Access\Response;

/**
 * Deliveries (S10 decision 3): admin and operator (deliveries.manage) create, edit while pending, assign, cancel and
 * complete; a courier (deliveries.update-status) only completes deliveries assigned to them and sees only those
 * (Delivery::visibleTo(): pending, plus completed in the last 30 days); out of scope = 404. Sales managers, finance
 * and operators read an order's deliveries through the order (Order::deliverySummary()), never through these
 * screens. Status checks here only pick the buttons: DeliveryWorkflow re-checks them under the lock.
 */
class DeliveryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('deliveries.view');
    }

    public function view(User $user, Delivery $delivery): Response
    {
        return $user->can('deliveries.view') && $delivery->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * A new delivery of an accepted order with something left to ship, for a client that isn't blocked (decision 7).
     */
    public function create(User $user, Order $order): Response
    {
        if (! $user->can('deliveries.manage')) {
            return Response::deny();
        }

        if ($order->status !== OrderStatus::Accepted) {
            return Response::deny(__('crm.documents.errors.wrong_status', ['status' => $order->status->label()]));
        }

        if ($order->company === null || ! $order->company->isActiveClient()) {
            return Response::deny(__('deliveries.errors.client_inactive'));
        }

        $open = array_filter($order->lineQuantities(), fn (array $line): bool => $line['goods'] && Quantity::milli($line['open']) > 0);

        return $open === [] ? Response::deny(__('deliveries.errors.nothing_open')) : Response::allow();
    }

    public function update(User $user, Delivery $delivery): Response
    {
        return $this->managed($user, $delivery);
    }

    /**
     * Pickup has no courier.
     */
    public function assign(User $user, Delivery $delivery): Response
    {
        $response = $this->managed($user, $delivery);

        if ($response->allowed() && $delivery->method === DeliveryMethod::Pickup) {
            return Response::deny(__('deliveries.errors.pickup_no_courier'));
        }

        return $response;
    }

    public function cancel(User $user, Delivery $delivery): Response
    {
        return $this->managed($user, $delivery);
    }

    /**
     * The assigned courier or deliveries.manage (the creator too: logged, decision 3 / G7), while pending.
     */
    public function complete(User $user, Delivery $delivery): Response
    {
        if (! $delivery->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('deliveries.manage') && ! ($user->can('deliveries.update-status') && $delivery->assigned_user_id === $user->id)) {
            return Response::deny();
        }

        return $delivery->status === DeliveryStatus::Pending
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $delivery->status->label()]));
    }

    /**
     * The delivery-note print/PDF (decision 3, 2026-11-11): deliveries.manage, or the courier it is assigned to while
     * it is in their scope. Managers print a cancelled one too (watermarked); a courier doesn't.
     */
    public function print(User $user, Delivery $delivery): Response
    {
        if (! $delivery->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if ($user->can('deliveries.manage')) {
            return Response::allow();
        }

        if (! ($user->can('deliveries.update-status') && $delivery->assigned_user_id === $user->id)) {
            return Response::deny();
        }

        return $delivery->status === DeliveryStatus::Cancelled
            ? Response::deny(__('crm.documents.errors.wrong_status', ['status' => $delivery->status->label()]))
            : Response::allow();
    }

    /**
     * Photos added after completion (decision 4, 2026-11-11): deliveries.manage, completed deliveries only, still at
     * most crm.delivery_photos.max in total (checked by DeliveryPhotos).
     */
    public function addPhotos(User $user, Delivery $delivery): Response
    {
        if (! $delivery->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('deliveries.manage')) {
            return Response::deny();
        }

        return $delivery->isCompleted()
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $delivery->status->label()]));
    }

    /**
     * A signed-note photo: deliveries.manage, or the courier who uploaded it while the delivery is in their scope.
     */
    public function viewPhoto(User $user, Delivery $delivery, Attachment $attachment): Response
    {
        if ($attachment->attachable_type !== $delivery->getMorphClass() || $attachment->attachable_id !== (string) $delivery->getKey() || ! $delivery->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->can('deliveries.manage') || $attachment->uploaded_by === $user->id ? Response::allow() : Response::deny();
    }

    private function managed(User $user, Delivery $delivery): Response
    {
        if (! $delivery->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('deliveries.manage')) {
            return Response::deny();
        }

        return $delivery->status === DeliveryStatus::Pending
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $delivery->status->label()]));
    }
}
