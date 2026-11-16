<?php

namespace App\Livewire\Crm\Orders\Concerns;

use App\Livewire\Crm\Purchasing\ExpectedHints;
use App\Models\Order;
use App\Services\Documents\CreditBlocked;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\StockChanged;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use Illuminate\Support\Facades\Gate;

/**
 * The commands of an order's panel (Accept, Cancel, Mark as completed), shared by the order page, the new-order
 * editor and the list's quick view, so all of them run the same permission checks. Each re-authorizes through
 * OrderPolicy and goes through OrderWorkflow, which re-checks the status under a row lock. Called from
 * x-crm.confirm-modal: a returned string is shown in the dialog, null closes it.
 */
trait OrderPanelActions
{
    public ?string $notice = null;

    abstract protected function panelOrder(): ?Order;

    /**
     * Accept, part 1: the reservation summary for the confirm modal (numbers as of now; re-checked on confirm).
     *
     * @return array{dialog?: array<string, mixed>, error?: string}
     */
    public function prepareAccept(OrderWorkflow $workflow): array
    {
        $order = $this->panelOrder();

        if ($order === null || ($error = $this->refusal('accept', $order)) !== null) {
            return ['error' => $error ?? __('orders.errors.gone')];
        }

        $order->load('items.product');

        if ($order->items->isEmpty()) {
            return ['error' => $this->failed(__('orders.errors.no_lines'))];
        }

        // S11 Part C: a blocked order never gets the dialog (the panel already says why).
        $credit = CreditPosition::check($order->company, $order);

        if ($credit['blocked']) {
            return ['error' => $this->failed(__('credit.errors.blocked'))];
        }

        $dialog = $this->acceptDialog($order, $workflow->stockPreview($order));
        $dialog['signature'] .= '|'.$credit['signature'];

        return ['dialog' => $dialog];
    }

    /**
     * "Accept anyway", part 1 (S11 Part C, spec §3.10): the normal accept preview plus the credit table, the overdue
     * invoices and, for a sole admin on their own order, the self-approval warning; reason required.
     *
     * @return array{dialog?: array<string, mixed>, error?: string}
     */
    public function prepareOverride(OrderWorkflow $workflow): array
    {
        $order = $this->panelOrder();

        if ($order === null) {
            return ['error' => __('orders.errors.gone')];
        }

        $this->authorize('acceptOverCredit', $order);
        $order->load('items.product');
        $credit = CreditPosition::check($order->company, $order);

        if (! $credit['blocked']) {
            return ['error' => $this->failed(__('credit.errors.not_blocked'))];
        }

        return ['dialog' => $this->overrideDialog($order, $workflow->stockPreview($order), $credit)];
    }

    /**
     * "Accept anyway", part 2: under lock; credit or stock changed meanwhile = the dialog stays with the new numbers.
     *
     * @return array{changed: bool, message: string, dialog: array<string, mixed>}|string|null
     */
    public function acceptOverCredit(OrderWorkflow $workflow, string $signature = '', string $reason = ''): array|string|null
    {
        $order = $this->panelOrder();

        if ($order === null) {
            return __('orders.errors.gone');
        }

        $this->authorize('acceptOverCredit', $order);

        if (trim($reason) === '') {
            return __('crm.confirm.reason_required');
        }

        [$stock, $creditSignature] = array_pad(explode('|', $signature, 2), 2, '');

        try {
            $workflow->acceptOverCredit($order, auth()->user(), $reason, $stock === '' ? null : $stock, $creditSignature === '' ? null : $creditSignature);
        } catch (CreditBlocked $exception) {
            return ['changed' => true, 'message' => $exception->getMessage(), 'dialog' => $this->overrideDialog($order, $workflow->stockPreview($order->fresh('items.product')), $exception->check)];
        } catch (StockChanged $exception) {
            return ['changed' => true, 'message' => $exception->getMessage(), 'dialog' => $this->overrideDialog($order, $exception->preview, CreditPosition::check($order->company, $order))];
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(__('credit.override.flash'));

        return null;
    }

    /**
     * "Ask finance to approve…" (Q10): optional comment; at most once per 30 minutes.
     */
    public function askFinance(OrderWorkflow $workflow, string $comment = ''): ?string
    {
        $order = $this->panelOrder();

        if ($order === null || ($error = $this->refusal('accept', $order)) !== null) {
            return $error ?? __('orders.errors.gone');
        }

        try {
            $sent = $workflow->requestCreditApproval($order, auth()->user(), $comment);
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(trans_choice('credit.ask.sent', $sent, ['count' => $sent]));

        return null;
    }

    /**
     * @param  array<string, mixed>  $preview  OrderWorkflow::stockPreview()
     * @param  array<string, mixed>  $credit  CreditPosition::check()
     * @return array<string, mixed>
     */
    protected function overrideDialog(Order $order, array $preview, array $credit): array
    {
        $accept = $this->acceptDialog($order, $preview);
        // Overdue invoices are credit rows (label + value); the warning list is only the stock shortage (QA S11).
        $overdue = $credit['overdue']->map(fn ($invoice): array => [
            __('credit.table.overdue').' '.$invoice->number,
            trans_choice('invoices.due.overdue_days', $invoice->overdueDays(), ['count' => $invoice->overdueDays()]).' · '.OfferDocument::money($invoice->remaining()),
        ])->values()->all();

        return [
            'title' => __('credit.override.title', ['number' => $order->number]),
            'body' => __('credit.override.body'),
            'confirm' => __('credit.override.confirm'),
            'busy' => $accept['busy'],
            'tone' => 'primary',
            'reason' => 'required',
            'reasonLabel' => __('credit.override.reason'),
            'summary' => [
                ...collect(CreditPosition::rows($credit, true))->map(fn (array $row): array => [$row[0], $row[1]])->all(),
                ...$overdue,
                ...$accept['summary'],
            ],
            'warningTitle' => $accept['warningTitle'] ?? null,
            'warnings' => $accept['warnings'],
            'note' => trim((OrderWorkflow::isSelfOverride($order, auth()->user()) ? __('credit.override.sole_admin').' ' : '').__('credit.override.note')),
            'signature' => $preview['signature'].'|'.$credit['signature'],
        ];
    }

    /**
     * Accept, part 2 (the dialog's confirm). When stock changed meanwhile the dialog stays open with the new numbers.
     *
     * @return array{changed: bool, message: string, dialog: array<string, mixed>}|string|null
     */
    public function acceptOrder(OrderWorkflow $workflow, string $signature = ''): array|string|null
    {
        $order = $this->panelOrder();

        if ($order === null || ($error = $this->refusal('accept', $order)) !== null) {
            return $error ?? null;
        }

        [$stock, $creditSignature] = array_pad(explode('|', $signature, 2), 2, '');

        try {
            $workflow->accept($order, auth()->user(), $stock === '' ? null : $stock, $creditSignature === '' ? null : $creditSignature);
        } catch (StockChanged $exception) {
            $dialog = $this->acceptDialog($order, $exception->preview);
            $dialog['signature'] .= '|'.CreditPosition::check($order->company, $order)['signature'];

            return ['changed' => true, 'message' => $exception->getMessage(), 'dialog' => $dialog];
        } catch (CreditBlocked $exception) {
            // Blocked meanwhile: the dialog says so and only Close is useful (spec §3.10).
            return $this->failed($exception->getMessage());
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(__('orders.flash.accepted'));

        return null;
    }

    public function cancelOrder(OrderWorkflow $workflow, string $reason = ''): ?string
    {
        $order = $this->panelOrder();

        if ($order === null || ($error = $this->refusal('cancel', $order)) !== null) {
            return $error ?? null;
        }

        $reason = trim($reason);

        if ($reason === '') {
            return __('crm.confirm.reason_required');
        }

        if (mb_strlen($reason) > 1000) {
            return __('validation.max.string', ['attribute' => __('crm.confirm.reason'), 'max' => 1000]);
        }

        try {
            $cancelled = $workflow->cancel($order, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done($cancelled->needsManualOneCCancel() ? __('orders.flash.cancelled_cancel_in_1c') : __('orders.flash.cancelled'));

        return null;
    }

    /**
     * "Mark as completed" (S10 decision 8): only for an accepted order with no goods lines.
     */
    public function completeOrder(OrderWorkflow $workflow): ?string
    {
        $order = $this->panelOrder();

        if ($order === null || ($error = $this->refusal('complete', $order)) !== null) {
            return $error ?? null;
        }

        try {
            $workflow->complete($order, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $this->failed($exception->getMessage());
        }

        $this->done(__('orders.flash.completed'));

        return null;
    }

    /**
     * The confirm-modal config of Accept: what gets reserved where, the short lines and the stock signature the
     * server checks the confirm against.
     *
     * @param  array<string, mixed>  $preview  OrderWorkflow::stockPreview()
     * @return array<string, mixed>
     */
    protected function acceptDialog(Order $order, array $preview): array
    {
        $warehouse = $preview['warehouse'] === null ? '—' : $preview['warehouse']['code'];
        // S12 G31: backorder lines name the stock expected from purchase orders (purchase-orders.view only).
        $productByLine = $order->items->mapWithKeys(fn ($item): array => [(int) $item->line_no => (int) $item->product_id]);
        $expected = ExpectedHints::for($productByLine->values()->all(), auth()->user());
        $short = collect($preview['lines'])->where('short', '>', 0)->map(fn (array $line): string => __('orders.accept.short_line', [
            'line' => $line['line_no'],
            'name' => $line['name'],
            'qty' => OfferDocument::quantity($line['qty']),
            'available' => OfferDocument::quantity(max(0, $line['available'])),
            'short' => OfferDocument::quantity($line['short']),
        ]).(isset($expected[$productByLine[$line['line_no']] ?? 0]) ? ' · '.$expected[$productByLine[$line['line_no']]] : ''))->values()->all();

        return [
            'title' => __('orders.accept.title', ['number' => $order->number]),
            'body' => __('orders.accept.body', ['warehouse' => $warehouse]),
            'confirm' => __('orders.accept.confirm'),
            'busy' => __('orders.accept.busy'),
            'tone' => 'primary',
            'summary' => [
                [__('orders.accept.reserved_full'), (string) $preview['reserved']],
                [__('orders.accept.short_count'), (string) $preview['short']],
                [__('orders.accept.services'), (string) $preview['services']],
            ],
            'warningTitle' => $short === [] ? null : __('orders.accept.short_title'),
            'warnings' => $short,
            'note' => $short === [] ? __('orders.accept.all_in_stock') : __('orders.accept.short_note'),
            'signature' => $preview['signature'],
        ];
    }

    /**
     * Lacking the permission or the scope fails hard (403/404); an order that merely moved on (stale page) gets the
     * reason returned instead.
     */
    private function refusal(string $ability, Order $order): ?string
    {
        $response = Gate::inspect($ability, $order);

        if ($response->allowed()) {
            return null;
        }

        $user = auth()->user();
        $permitted = match ($ability) {
            'cancel' => $user->can('orders.cancel'),
            'complete' => $user->can('orders.manage') || $user->can('deliveries.manage'),
            default => $user->can('orders.manage'),
        };

        if (! $order->isVisibleTo($user) || ! $permitted) {
            $response->authorize();
        }

        $order->refresh();

        return $this->failed($response->message() ?? __('crm.documents.errors.wrong_status', ['status' => $order->status->label()]));
    }

    private function failed(string $message): string
    {
        $this->addError('transition', $message);
        $this->panelOrder()?->refresh();

        return $message;
    }

    private function done(string $notice): void
    {
        $this->resetErrorBag('transition');
        $this->panelOrder()?->refresh();
        $this->notice = $notice;
    }
}
