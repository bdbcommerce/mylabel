<?php

namespace App\Livewire\Crm\Offers\Concerns;

use App\Models\Offer;
use App\Services\Documents\OfferPublicLink;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Registrations\WebsiteDrafts;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/**
 * The commands of an offer's panel, shared by the full page (Show) and the list's quick view (Index) so both
 * run the same permission checks (user, 2026-10-18 parity rule). Each action re-authorizes through OfferPolicy
 * and goes through OfferWorkflow / OfferPublicLink, which re-check the status under a row lock. Called from
 * x-crm.confirm-modal: a returned string is shown in the dialog, null closes it.
 */
trait OfferPanelActions
{
    public ?string $notice = null;

    /**
     * The offer the panel shows.
     */
    abstract protected function panelOffer(): ?Offer;

    /**
     * Mark as sent to the chosen recipient; the customer link is created/enabled if needed and copied.
     */
    public function send(OfferWorkflow $workflow, ?int $recipientUserId = null): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('send', $offer)) !== null) {
            return $error ?? null;
        }

        try {
            $sent = $workflow->send($offer, auth()->user(), $recipientUserId);
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->dispatch('crm-copy', text: $sent->publicUrl());
        $this->done(__('crm.offer_ui.flash.sent_copied'));

        return null;
    }

    /**
     * Staff "Create order" (replaced "Record acceptance", user 2026-10-18): accept + create the order, then open it.
     */
    public function createOrder(OfferWorkflow $workflow): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('accept', $offer)) !== null) {
            return $error ?? null;
        }

        try {
            $order = $workflow->accept($offer, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        if (Route::has('crm.orders.show') && auth()->user()->can('view', $order)) {
            $this->redirectRoute('crm.orders.show', $order);

            return null;
        }

        $this->done(__('crm.offer_ui.flash.order_created', ['number' => $order->number]));

        return null;
    }

    public function reject(OfferWorkflow $workflow, string $reason = ''): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('reject', $offer)) !== null) {
            return $error ?? null;
        }

        // The reason is optional (user decision); only its length is checked.
        $reason = trim($reason);

        if (mb_strlen($reason) > 1000) {
            return __('validation.max.string', ['attribute' => __('crm.confirm.reason'), 'max' => 1000]);
        }

        try {
            $workflow->reject($offer, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(__('crm.offers.flash.rejected'));

        return null;
    }

    public function unarchive(OfferWorkflow $workflow): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('unarchive', $offer)) !== null) {
            return $error ?? null;
        }

        try {
            $workflow->unarchive($offer, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(__('crm.offers.flash.unarchived'));

        return null;
    }

    public function delete(OfferWorkflow $workflow): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('delete', $offer)) !== null) {
            return $error ?? null;
        }

        try {
            $workflow->delete($offer, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        session()->flash('status', __('crm.offers.flash.deleted'));
        $this->redirectRoute('crm.offers', navigate: false);

        return null;
    }

    /**
     * Tick Public (creating the code if needed) or untick it.
     */
    public function setLinkPublic(OfferPublicLink $links, bool $public): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('manageLink', $offer)) !== null) {
            return $error ?? null;
        }

        try {
            $public ? $links->enable($offer) : $links->disable($offer);
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(__($public ? 'crm.offer_ui.flash.link_enabled' : 'crm.offer_ui.flash.link_disabled'));

        return null;
    }

    public function regenerateLink(OfferPublicLink $links): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null || ($error = $this->refusal('manageLink', $offer)) !== null) {
            return $error ?? null;
        }

        try {
            $fresh = $links->regenerate($offer);
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->dispatch('crm-copy', text: $fresh->publicUrl());
        $this->done(__('crm.offer_ui.flash.link_regenerated'));

        return null;
    }

    /**
     * Website request (S4): make the requester, a pending contact of an approved client, an active contact (and so a
     * Send recipient). Needs customers.manage and the offer in scope.
     */
    public function confirmRequesterContact(WebsiteDrafts $drafts): ?string
    {
        $offer = $this->panelOffer();

        if ($offer === null) {
            return null;
        }

        Gate::authorize('view', $offer);
        $this->authorize('customers.manage');

        try {
            $drafts->confirmRequester($offer, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->contactConfirmed();
        $this->done(__('website.crm.offer.contact_confirmed', ['name' => $offer->requester?->name ?? '—']));

        return null;
    }

    /**
     * Hook for components that cache the client's contacts (the draft editor).
     */
    protected function contactConfirmed(): void {}

    /**
     * Lacking the permission or the scope still fails hard (403/404); if the offer merely moved on to another
     * status (someone else acted, the page is stale) the reason is returned and shown instead.
     */
    private function refusal(string $ability, Offer $offer): ?string
    {
        $response = Gate::inspect($ability, $offer);

        if ($response->allowed()) {
            return null;
        }

        $user = auth()->user();

        if (! $offer->isVisibleTo($user) || ! $user->can('offers.manage')) {
            $response->authorize();
        }

        $offer->refresh();

        return $this->failed($response->message() ?? __('crm.documents.errors.wrong_status', ['status' => $offer->status->label()]));
    }

    private function failed(string $message): string
    {
        $this->addError('transition', $message);
        $this->panelOffer()?->refresh();

        return $message;
    }

    private function done(string $notice): void
    {
        $this->resetErrorBag('transition');
        $this->panelOffer()?->refresh();
        $this->notice = $notice;
    }
}
