<?php

namespace App\Policies;

use App\Enums\ClientInvoiceStatus;
use App\Models\ClientInvoice;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Client invoices (S11 roadmap decisions, review §7): create, edit draft, issue, delete draft and cancel =
 * client-invoices.manage (admin, finance). Viewing = client-invoices.view with ClientInvoice::visibleTo() (sales
 * managers through the order scope; out of scope = 404). Status checks only pick the buttons: InvoiceWorkflow
 * re-checks them under lock.
 */
class ClientInvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('client-invoices.view');
    }

    public function view(User $user, ClientInvoice $invoice): Response
    {
        return $invoice->isVisibleTo($user) ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->can('client-invoices.manage');
    }

    public function update(User $user, ClientInvoice $invoice): Response
    {
        return $this->allowed($user, $invoice, [ClientInvoiceStatus::Draft]);
    }

    public function issue(User $user, ClientInvoice $invoice): Response
    {
        return $this->allowed($user, $invoice, [ClientInvoiceStatus::Draft]);
    }

    public function delete(User $user, ClientInvoice $invoice): Response
    {
        return $this->allowed($user, $invoice, [ClientInvoiceStatus::Draft]);
    }

    /**
     * Issued, partly paid or paid. Active allocations make it a disabled button with the reason (the workflow
     * refuses it too).
     */
    public function cancel(User $user, ClientInvoice $invoice): Response
    {
        return $this->allowed($user, $invoice, [ClientInvoiceStatus::Issued, ClientInvoiceStatus::PartiallyPaid, ClientInvoiceStatus::Paid]);
    }

    /**
     * Print / PDF: from issue on (a draft has no number, spec Q3).
     */
    public function print(User $user, ClientInvoice $invoice): Response
    {
        if (! $invoice->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $invoice->isDraft() ? Response::deny() : Response::allow();
    }

    /**
     * @param  list<ClientInvoiceStatus>  $statuses
     */
    private function allowed(User $user, ClientInvoice $invoice, array $statuses): Response
    {
        if (! $invoice->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        if (! $user->can('client-invoices.manage')) {
            return Response::deny();
        }

        return in_array($invoice->status, $statuses, true)
            ? Response::allow()
            : Response::deny(__('crm.documents.errors.wrong_status', ['status' => $invoice->status->label()]));
    }
}
