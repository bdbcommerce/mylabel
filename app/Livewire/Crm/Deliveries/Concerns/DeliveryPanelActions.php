<?php

namespace App\Livewire\Crm\Deliveries\Concerns;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * The commands of a delivery's panel (Assign courier, Cancel), shared by the delivery page and the list's quick view.
 * DeliveryWorkflow authorises through DeliveryPolicy and re-checks the status under the lock. Lacking the right or
 * the scope fails hard (403/404); a delivery that merely moved on (stale page) gets the reason back in the dialog.
 * Called from x-crm.confirm-modal: a returned string is shown in the dialog, null closes it.
 */
trait DeliveryPanelActions
{
    public ?string $notice = null;

    abstract protected function panelDelivery(): ?Delivery;

    public function cancelDelivery(DeliveryWorkflow $workflow, string $reason = ''): ?string
    {
        $delivery = $this->panelDelivery();

        if ($delivery === null) {
            return __('deliveries.errors.gone');
        }

        if (trim($reason) === '') {
            return __('crm.confirm.reason_required');
        }

        return $this->run(fn () => $workflow->cancel($delivery, auth()->user(), mb_substr($reason, 0, 1000)), $delivery, __('deliveries.ui.flash.cancelled'));
    }

    public function assignCourier(DeliveryWorkflow $workflow, string $courierId = ''): ?string
    {
        $delivery = $this->panelDelivery();

        if ($delivery === null) {
            return __('deliveries.errors.gone');
        }

        return $this->run(fn () => $workflow->assign($delivery, auth()->user(), $courierId === '' ? null : (int) $courierId), $delivery, __('deliveries.ui.flash.assigned'));
    }

    /**
     * Staff who can take deliveries (the delivery role), with how many pending deliveries each has on the
     * delivery's planned day.
     *
     * @return Collection<int, array{value: string, label: string}>
     */
    public static function courierOptions(?Delivery $delivery): Collection
    {
        $day = $delivery?->planned_at;
        $counts = $day === null ? collect() : Delivery::query()
            ->where('status', DeliveryStatus::Pending)
            ->whereBetween('planned_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->whereNotNull('assigned_user_id')
            ->groupBy('assigned_user_id')->selectRaw('assigned_user_id, count(*) as aggregate')->pluck('aggregate', 'assigned_user_id');

        return User::role('delivery')->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $user): array => [
                'value' => (string) $user->id,
                'label' => $day === null ? $user->name : __('deliveries.ui.assign.option', ['name' => $user->name, 'count' => (int) ($counts[$user->id] ?? 0), 'date' => self::dayLabel($day)]),
            ]);
    }

    /**
     * "12-noyabr" in uz (the natural written form), "12 нояб." / "12 Nov" otherwise.
     */
    private static function dayLabel(CarbonInterface $day): string
    {
        return app()->getLocale() === 'uz' ? mb_strtolower($day->translatedFormat('j-F')) : $day->translatedFormat('j M');
    }

    private function run(callable $action, Delivery $delivery, string $notice): ?string
    {
        try {
            $action();
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            if (! $delivery->fresh()?->isVisibleTo(auth()->user()) || ! auth()->user()->can('deliveries.manage')) {
                throw $exception;
            }

            return $exception->getMessage();
        }

        $this->resetErrorBag('transition');
        $this->notice = $notice;
        $this->afterPanelAction();

        return null;
    }

    protected function afterPanelAction(): void {}
}
