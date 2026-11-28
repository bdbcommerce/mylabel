<?php

namespace App\Livewire\Crm\Tenders\Concerns;

use App\Enums\OfferStatus;
use App\Models\Attachment;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Tender;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Tenders\TenderFiles;
use App\Services\Tenders\TenderWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The tender commands (S15 spec §3), called from x-crm.confirm-modal: a returned string is shown in the dialog (it
 * stays open), null closes it. Each dialog carries the state stamp it was built from; a tender or offer that changed
 * since answers "Tender yoki taklif oʻzgardi. Sahifani yangilang." and saves nothing. TenderWorkflow authorises
 * (TenderPolicy) and re-checks everything under the tender → offer lock.
 */
trait TenderCommands
{
    public ?string $notice = null;

    abstract protected function panelTender(): ?Tender;

    protected function afterTenderCommand(): void {}

    /**
     * What a dialog was built from: the tender, its offer and that offer's order.
     */
    public static function stampOf(Tender $tender): string
    {
        $offer = $tender->offer_id === null ? null : Offer::withTrashed()->find($tender->offer_id, ['id', 'status', 'updated_at', 'deleted_at', 'manager_id']);
        $order = $offer === null ? null : Order::withTrashed()->where('offer_id', $offer->id)->first(['id', 'status', 'deleted_at']);

        return md5(implode('|', [
            $tender->id, $tender->status->value, $tender->offer_id, $tender->manager_id, $tender->deadline_at?->toIso8601String(),
            $offer?->status->value, $offer?->updated_at?->toIso8601String(), $offer?->deleted_at?->toIso8601String(), $offer?->manager_id,
            $order?->id, $order?->status->value, $order?->deleted_at?->toIso8601String(),
        ]));
    }

    public function submitTender(TenderWorkflow $workflow, string $stamp = '', string $recipient = ''): ?string
    {
        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $recipient): string {
            $offer = $tender->offer_id === null ? null : Offer::withTrashed()->find($tender->offer_id);
            $sendDraft = $offer?->status === OfferStatus::Draft;
            $workflow->submit($tender, auth()->user(), $sendDraft, ctype_digit($recipient) ? (int) $recipient : null);

            if ($sendDraft && ($sent = $offer->fresh()) !== null && $sent->status === OfferStatus::Sent && $sent->hasLiveLink()) {
                $this->dispatch('crm-copy', text: $sent->publicUrl());
            }

            return __($sendDraft ? 'tenders_ui.flash.submitted_sent' : 'tenders_ui.flash.submitted');
        });
    }

    /**
     * Won: returns the order to open (the success dialog), or the refusal.
     *
     * @return array{url: ?string, message: string}|string
     */
    public function markWon(TenderWorkflow $workflow, string $stamp = '', string $portalRef = ''): array|string
    {
        $result = null;
        $error = $this->runTender($stamp, function (Tender $tender) use ($workflow, $portalRef, &$result): string {
            $hadOrder = $tender->offer_id !== null && Order::query()->where('offer_id', $tender->offer_id)->exists();
            $order = $workflow->won($tender, auth()->user(), $portalRef);
            $message = __($hadOrder ? 'tenders_ui.dialogs.won_done_linked' : 'tenders_ui.dialogs.won_done_created', ['order' => $order->number]);
            $result = ['url' => auth()->user()->can('view', $order) ? route('crm.orders.show', $order) : null, 'message' => $message];

            return $message;
        });

        return $error ?? $result;
    }

    public function markLost(TenderWorkflow $workflow, string $stamp = '', string $reason = '', string $text = '', string $winner = '', string $price = ''): ?string
    {
        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $reason, $text, $winner, $price): string {
            $workflow->lose($tender, auth()->user(), $reason, $text, $winner, $price);

            return __('tenders_ui.flash.lost');
        });
    }

    public function cancelTender(TenderWorkflow $workflow, string $stamp = '', string $reason = ''): ?string
    {
        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $reason): string {
            $workflow->cancel($tender, auth()->user(), $reason);

            return __('tenders_ui.flash.cancelled');
        });
    }

    public function backToPreparing(TenderWorkflow $workflow, string $stamp = '', string $reason = '', string $date = '', string $time = ''): ?string
    {
        if (($date === '') !== ($time === '')) {
            return __('tenders.errors.deadline_required');
        }

        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $reason, $date, $time): string {
            $deadline = null;

            if ($date !== '') {
                try {
                    $deadline = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$time, (string) config('app.timezone'));
                } catch (Throwable) {
                    throw new TransitionNotAllowed(__('tenders.errors.deadline_invalid'));
                }
            }

            $workflow->backToPreparing($tender, auth()->user(), $reason, $deadline);

            return __('tenders_ui.flash.back');
        });
    }

    public function reopenTender(TenderWorkflow $workflow, string $stamp = '', string $reason = ''): ?string
    {
        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $reason): string {
            $workflow->reopen($tender, auth()->user(), $reason);

            return __('tenders_ui.flash.reopened');
        });
    }

    public function linkTenderOffer(TenderWorkflow $workflow, string $stamp = '', string $offerId = '', string $reason = ''): ?string
    {
        if ($offerId === '') {
            return __('tenders_ui.dialogs.link_required');
        }

        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $offerId, $reason): string {
            $offer = Offer::query()->find($offerId) ?? throw new TransitionNotAllowed(__('crm.offers.errors.gone'));
            $replacing = $tender->offer_id !== null;
            $workflow->linkOffer($tender, $offer, auth()->user(), $reason);

            return __($replacing ? 'tenders_ui.flash.replaced' : 'tenders_ui.flash.linked');
        });
    }

    public function unlinkTenderOffer(TenderWorkflow $workflow, string $stamp = ''): ?string
    {
        return $this->runTender($stamp, function (Tender $tender) use ($workflow): string {
            $workflow->unlinkOffer($tender, auth()->user());

            return __('tenders_ui.flash.unlinked');
        });
    }

    public function reassignTender(TenderWorkflow $workflow, string $stamp = '', string $managerId = ''): ?string
    {
        if (! ctype_digit($managerId)) {
            return __('tenders_ui.reassign.required');
        }

        return $this->runTender($stamp, function (Tender $tender) use ($workflow, $managerId): string {
            $workflow->reassign($tender, auth()->user(), (int) $managerId);

            return __('tenders_ui.reassign.done');
        });
    }

    public function deleteTenderFile(TenderFiles $files, int $attachmentId = 0, string $reason = ''): ?string
    {
        return $this->runTender(null, function (Tender $tender) use ($files, $attachmentId, $reason): string {
            $attachment = Attachment::query()->find($attachmentId) ?? throw new TransitionNotAllowed(__('tenders.errors.changed'));
            $files->delete($tender, $attachment, auth()->user(), $reason);

            return __('tenders_ui.files.deleted');
        });
    }

    /**
     * @param  callable(Tender): string  $action  returns the notice
     */
    private function runTender(?string $stamp, callable $action): ?string
    {
        $tender = $this->panelTender();

        if ($tender === null) {
            return __('tenders.errors.changed');
        }

        $fresh = Tender::query()->find($tender->id);

        if ($fresh === null || ($stamp !== null && $stamp !== '' && ! hash_equals(self::stampOf($fresh), $stamp))) {
            return __('tenders.errors.changed');
        }

        try {
            $this->notice = $action($fresh);
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        } catch (AuthorizationException $exception) {
            if (! $fresh->isVisibleTo(auth()->user())) {
                throw $exception;
            }

            $message = $exception->getMessage();

            return $message !== '' && $message !== 'This action is unauthorized.' ? $message : __('tenders.errors.changed');
        }

        $this->afterTenderCommand();

        return null;
    }
}
