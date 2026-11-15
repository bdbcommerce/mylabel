<?php

namespace App\Livewire\Crm\Invoices\Concerns;

use App\Models\ClientInvoice;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\InvoiceChanged;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * The commands of an invoice's panel (Issue…, Delete draft…, Cancel invoice…), shared by the invoice page and the
 * list's quick view. Each re-authorises through ClientInvoicePolicy and goes through InvoiceWorkflow, which re-checks
 * the state under lock. Lacking the right or the scope fails hard (403/404); an invoice that merely moved on gets the
 * reason back in the dialog. Called from x-crm.confirm-modal: a returned string is shown there, null closes it.
 */
trait InvoicePanelActions
{
    public ?string $notice = null;

    abstract protected function panelInvoice(): ?ClientInvoice;

    /**
     * Issue, part 1: the confirm dialog (client, delivery, lines, total, due date; blocked / zero notes).
     *
     * @return array{dialog?: array<string, mixed>, error?: string}
     */
    public function prepareIssue(InvoiceWorkflow $workflow): array
    {
        $invoice = $this->panelInvoice();

        if ($invoice === null || ($error = $this->invoiceRefusal('issue', $invoice)) !== null) {
            return ['error' => $error ?? __('invoices.errors.gone')];
        }

        if ($this->beforeIssue() === false) {
            return ['error' => __('invoices.errors.save_first')];
        }

        $fresh = $invoice->fresh();

        // A hand-picked due date that has passed: say so before the dialog (Part A QA follow-up c).
        if ($fresh->due_date_manual && $fresh->due_date !== null && $fresh->due_date->lt(today())) {
            return ['error' => $this->invoiceFailed(__('invoices.errors.due_passed_pick_again', ['date' => $fresh->due_date->translatedFormat('j M Y')]))];
        }

        return ['dialog' => $this->issueDialog($invoice, $workflow->issuePreview($fresh))];
    }

    /**
     * Issue, part 2. When the lines / total / due date changed meanwhile the dialog stays open with the new numbers.
     *
     * @return array{changed: bool, message: string, dialog: array<string, mixed>}|string|null
     */
    public function issueInvoice(InvoiceWorkflow $workflow, string $signature = ''): array|string|null
    {
        $invoice = $this->panelInvoice();

        if ($invoice === null || ($error = $this->invoiceRefusal('issue', $invoice)) !== null) {
            return $error;
        }

        try {
            $issued = $workflow->issue($invoice, auth()->user(), $signature === '' ? null : $signature);
        } catch (InvoiceChanged $exception) {
            return ['changed' => true, 'message' => $exception->getMessage(), 'dialog' => $this->issueDialog($invoice, $exception->preview)];
        } catch (TransitionNotAllowed $exception) {
            return $this->invoiceFailed($exception->getMessage());
        }

        $this->invoiceDone(__('invoices.issue.flash', ['number' => $issued->number]));

        return null;
    }

    public function deleteInvoice(InvoiceWorkflow $workflow): ?string
    {
        $invoice = $this->panelInvoice();

        if ($invoice === null || ($error = $this->invoiceRefusal('delete', $invoice)) !== null) {
            return $error;
        }

        try {
            $workflow->deleteDraft($invoice, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $this->invoiceFailed($exception->getMessage());
        }

        $this->afterInvoiceDeleted($invoice);

        return null;
    }

    public function cancelInvoice(InvoiceWorkflow $workflow, string $reason = ''): ?string
    {
        $invoice = $this->panelInvoice();

        if ($invoice === null || ($error = $this->invoiceRefusal('cancel', $invoice)) !== null) {
            return $error;
        }

        $reason = trim($reason);

        if ($reason === '') {
            return __('crm.confirm.reason_required');
        }

        if (mb_strlen($reason) > 1000) {
            return __('validation.max.string', ['attribute' => __('crm.confirm.reason'), 'max' => 1000]);
        }

        try {
            $cancelled = $workflow->cancel($invoice, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            return $this->invoiceFailed($exception->getMessage());
        }

        $this->invoiceDone($cancelled->needsManualOneCCancel() ? __('invoices.cancel.flash_1c') : __('invoices.cancel.flash'));

        return null;
    }

    /**
     * @param  array<string, mixed>  $preview  InvoiceWorkflow::issuePreview()
     * @return array<string, mixed>
     */
    protected function issueDialog(ClientInvoice $invoice, array $preview): array
    {
        $invoice->loadMissing(['company', 'delivery']);
        $due = Carbon::parse($preview['due_date']);
        $notes = array_values(array_filter([
            $preview['blocked'] ? __('invoices.issue.blocked_note') : null,
            $preview['zero'] ? __('invoices.issue.zero_note') : null,
            $preview['added_services'] > 0 ? trans_choice('invoices.issue.services_added', $preview['added_services'], ['count' => $preview['added_services']]) : null,
        ]));

        return [
            'title' => __('invoices.issue.title'),
            'body' => __('invoices.issue.body'),
            'confirm' => __('invoices.issue.confirm'),
            'busy' => __('crm.confirm.working'),
            'tone' => 'primary',
            'summary' => [
                [__('invoices.fields.client'), (string) $invoice->company?->displayName()],
                [__('invoices.fields.basis'), $invoice->delivery?->number ?? __('invoices.basis.services')],
                [__('invoices.issue.lines'), (string) $preview['lines']],
                [__('invoices.fields.total'), OfferDocument::money($preview['total']).' '.__('crm.documents.currency')],
                [__('invoices.fields.due_date'), $due->translatedFormat('j M Y').' · '.InvoiceBilling::basisLabel($preview['days'], $preview['basis'])],
            ],
            'warningTitle' => null,
            'warnings' => [],
            'note' => $notes === [] ? null : implode(' ', $notes),
            'signature' => $preview['signature'],
        ];
    }

    /**
     * The draft page saves pending edits before Issue; false = they didn't validate (errors shown on the page).
     */
    protected function beforeIssue(): bool
    {
        return true;
    }

    protected function afterInvoiceDeleted(ClientInvoice $invoice): void {}

    private function invoiceRefusal(string $ability, ClientInvoice $invoice): ?string
    {
        $response = Gate::inspect($ability, $invoice);

        if ($response->allowed()) {
            return null;
        }

        if (! $invoice->isVisibleTo(auth()->user()) || ! auth()->user()->can('client-invoices.manage')) {
            $response->authorize();
        }

        $invoice->refresh();

        return $this->invoiceFailed($response->message() ?? __('crm.documents.errors.wrong_status', ['status' => $invoice->status->label()]));
    }

    private function invoiceFailed(string $message): string
    {
        $this->addError('transition', $message);
        $this->panelInvoice()?->refresh();

        return $message;
    }

    private function invoiceDone(string $notice): void
    {
        $this->resetErrorBag('transition');
        $this->panelInvoice()?->refresh();
        $this->notice = $notice;
        $this->afterInvoiceAction();
    }

    protected function afterInvoiceAction(): void {}
}
