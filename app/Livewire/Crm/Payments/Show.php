<?php

namespace App\Livewire\Crm\Payments;

use App\Enums\InvestmentAgreementStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Crm\Concerns\CreatesRefunds;
use App\Models\ClientInvoice;
use App\Models\InvestmentAgreement;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Investments\InvestmentContributions;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\PaymentAllocations;
use App\Services\Payments\PaymentChanged;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One payment (S11 spec §3.6) on x-crm.document-page: its "lines" are the allocations (removed ones on request), then
 * the Allocate card (the company's open invoices, oldest due first, an amount per row, Fill remaining, Oldest due
 * first, a live total, a confirm with each invoice's new status, re-checked under lock). The panel holds the 1C data,
 * amounts, the company credit, flags and history, plus "Refund money…" (credit > 0) and "Mark reviewed" (a flag).
 * Nothing about the payment itself is editable: 1C owns it. Admin and finance only.
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use CreatesRefunds;

    public Payment $payment;

    /** @var array<string, string> client_invoices.id => amount typed */
    public array $amounts = [];

    public bool $showRemoved = false;

    #[Url(as: 'invoice', except: '')]
    public string $preselect = '';

    public ?string $notice = null;

    public function mount(Payment $payment): void
    {
        $this->authorize('view', $payment);
        $this->payment = $payment;

        if ($this->preselect !== '' && $this->openInvoices->has($this->preselect)) {
            $this->fillRemaining($this->preselect);
        }
    }

    #[Computed]
    public function canAllocate(): bool
    {
        return auth()->user()->can('allocate', $this->payment);
    }

    #[Computed]
    public function refusal(): ?string
    {
        return PaymentAllocations::refusal($this->payment);
    }

    /**
     * The company's issued / partly paid invoices, oldest due date first.
     *
     * @return Collection<string, ClientInvoice>
     */
    #[Computed]
    public function openInvoices(): Collection
    {
        if ($this->payment->company_id === null) {
            return collect();
        }

        return ClientInvoice::query()->where('company_id', $this->payment->company_id)->whereIn('status', ClientInvoice::OPEN_STATUSES)
            ->orderBy('due_date')->orderBy('number')->get()->keyBy('id');
    }

    /**
     * What may still be allocated: min(this payment's unallocated amount, the company credit), review E6.
     */
    #[Computed]
    public function available(): float
    {
        return PaymentAllocations::available($this->payment);
    }

    #[Computed]
    public function credit(): ?float
    {
        return $this->payment->company_id === null ? null : CreditPosition::credit($this->payment->company_id);
    }

    /**
     * Σ of the amounts typed (whole sums).
     */
    #[Computed]
    public function typedTotal(): float
    {
        return (float) collect($this->amounts)->sum(fn ($amount): int => (int) (PaymentAllocations::parseAmount($amount) ?: 0));
    }

    /**
     * Inline errors per row: more than the invoice's remaining amount.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function rowErrors(): array
    {
        $errors = [];

        foreach ($this->amounts as $id => $amount) {
            $value = PaymentAllocations::parseAmount($amount);
            $invoice = $this->openInvoices->get($id);

            if ($value === false) {
                $errors[$id] = __('payments.allocate.errors.invalid');

                continue;
            }

            if ($invoice !== null && $value > $invoice->remaining()) {
                $errors[$id] = __('payments.allocate.errors.row_over', ['amount' => OfferDocument::money($invoice->remaining())]);
            }
        }

        return $errors;
    }

    /**
     * "Qoldiqni toʻldirish": min(the invoice's remaining, what's still unallocated after the other rows).
     */
    public function fillRemaining(string $invoiceId): void
    {
        $invoice = $this->openInvoices->get($invoiceId);

        if ($invoice === null) {
            return;
        }

        unset($this->amounts[$invoiceId]);
        $left = max(0, $this->available - $this->typedTotal());
        unset($this->typedTotal);
        $amount = (int) min($left, $invoice->remaining());
        $this->amounts[$invoiceId] = $amount > 0 ? (string) $amount : '';
        unset($this->typedTotal, $this->rowErrors);
    }

    /**
     * "Eng eski muddatdan": fills the rows top-down until the payment's unallocated amount is used.
     */
    public function fillOldestFirst(): void
    {
        $this->amounts = [];
        $left = $this->available;

        foreach ($this->openInvoices as $id => $invoice) {
            $amount = (int) min($left, $invoice->remaining());

            if ($amount <= 0) {
                break;
            }

            $this->amounts[$id] = (string) $amount;
            $left -= $amount;
        }

        unset($this->typedTotal, $this->rowErrors);
    }

    public function updatedAmounts(): void
    {
        unset($this->typedTotal, $this->rowErrors);
    }

    /**
     * Allocate, part 1: the confirm dialog (each invoice's new paid amount and status).
     *
     * @return array{dialog?: array<string, mixed>, error?: string}
     */
    public function prepareAllocate(PaymentAllocations $allocations): array
    {
        $this->authorize('allocate', $this->payment);
        $this->payment->refresh();

        if (($refusal = PaymentAllocations::refusal($this->payment)) !== null) {
            return ['error' => $this->fail($refusal)];
        }

        if ($this->rowErrors !== []) {
            return ['error' => $this->fail(__('payments.allocate.errors.fix_rows'))];
        }

        if ($this->typedTotal <= 0) {
            return ['error' => $this->fail(__('payments.allocate.errors.nothing'))];
        }

        if ($this->typedTotal > $this->available) {
            return ['error' => $this->fail(__('payments.allocate.errors.over_payment', ['amount' => OfferDocument::money($this->available)]))];
        }

        return ['dialog' => $this->allocateDialog($allocations->preview($this->payment, $this->amounts))];
    }

    /**
     * Allocate, part 2: under lock; a change meanwhile keeps the dialog open with the fresh numbers.
     *
     * @return array{changed: bool, message: string, dialog: array<string, mixed>}|string|null
     */
    public function allocate(PaymentAllocations $allocations, string $signature = ''): array|string|null
    {
        $this->authorize('allocate', $this->payment);

        try {
            $allocations->allocate($this->payment, auth()->user(), $this->amounts, $signature === '' ? null : $signature);
        } catch (PaymentChanged $exception) {
            return ['changed' => true, 'message' => $exception->getMessage(), 'dialog' => $this->allocateDialog($exception->preview)];
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return $exception->getMessage();
        }

        $this->amounts = [];
        $this->done(__('payments.allocate.flash'));

        return null;
    }

    public function removeAllocation(PaymentAllocations $allocations, int $allocationId, string $reason = ''): ?string
    {
        $this->authorize('allocate', $this->payment);
        $allocation = PaymentAllocation::query()->where('payment_id', $this->payment->id)->find($allocationId);

        if ($allocation === null) {
            return __('payments.allocate.errors.already_removed');
        }

        try {
            $allocations->remove($allocation, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->done(__('payments.remove.flash'));

        return null;
    }

    /**
     * S12b spec §3.8: "Hissa sifatida bogʻlash…" — the payer's draft / active agreements.
     *
     * @return Collection<int, InvestmentAgreement>
     */
    #[Computed]
    public function linkableAgreements(): Collection
    {
        if ($this->payment->company_id === null || ! auth()->user()->can('investments.manage')) {
            return collect();
        }

        return InvestmentAgreement::query()->where('company_id', $this->payment->company_id)
            ->whereIn('status', InvestmentAgreementStatus::acceptingContributions())->orderBy('number')->get(['id', 'number', 'status', 'starts_on', 'ends_on']);
    }

    public function linkContribution(InvestmentContributions $contributions, string $agreementId = ''): ?string
    {
        $agreement = $this->linkableAgreements->firstWhere('id', $agreementId);

        if ($agreement === null) {
            return __('investments_ui.po.pick');
        }

        try {
            $contributions->link($agreement, $this->payment, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->done(__('investments_ui.flash.linked', ['number' => $agreement->number]));

        return null;
    }

    public function unlinkContribution(InvestmentContributions $contributions, string $reason = ''): ?string
    {
        $contribution = $this->payment->investmentContribution;

        if ($contribution === null) {
            return null;
        }

        try {
            $contributions->unlink($contribution, auth()->user(), $reason);
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        } catch (ValidationException $exception) {
            return collect($exception->errors())->flatten()->first();
        }

        $this->done(__('investments_ui.flash.unlinked'));

        return null;
    }

    public function markReviewed(PaymentAllocations $allocations): ?string
    {
        try {
            $allocations->markReviewed($this->payment, auth()->user());
        } catch (TransitionNotAllowed $exception) {
            return $exception->getMessage();
        }

        $this->done(__('payments.review.flash'));

        return null;
    }

    /**
     * @param  array<string, mixed>  $preview  PaymentAllocations::preview()
     * @return array<string, mixed>
     */
    private function allocateDialog(array $preview): array
    {
        return [
            'title' => __('payments.allocate.confirm_title', ['number' => $this->payment->number]),
            'body' => __('payments.allocate.confirm_body'),
            'confirm' => __('payments.allocate.confirm'),
            'busy' => __('crm.confirm.working'),
            'tone' => 'primary',
            'summary' => collect($preview['rows'])->map(fn (array $row): array => [
                $row['invoice']->number.' · '.OfferDocument::money($row['amount']),
                __('payments.allocate.new_state', ['paid' => OfferDocument::money($row['paid']), 'total' => OfferDocument::money($row['invoice']->total), 'status' => $row['status']->label()]),
            ])->push([__('payments.allocate.left'), OfferDocument::money(max(0, $preview['unallocated'] - $preview['total'])).' '.__('crm.documents.currency')])->values()->all(),
            'warningTitle' => null,
            'warnings' => [],
            'note' => null,
            'signature' => $preview['signature'],
        ];
    }

    private function fail(string $message): string
    {
        $this->addError('transition', $message);

        return $message;
    }

    private function done(string $notice): void
    {
        $this->resetErrorBag();
        $this->payment->refresh();
        $this->notice = $notice;
        unset($this->openInvoices, $this->credit, $this->available, $this->typedTotal, $this->rowErrors, $this->refusal);
    }

    protected function afterRefundCreated(): void
    {
        unset($this->credit);
    }

    public function render(): View
    {
        $this->payment->load([
            'company', 'refund',
            'allocations' => fn ($query) => $query->with(['allocatable', 'creator:id,name', 'remover:id,name'])->orderBy('created_at')->orderBy('id'),
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);

        return view('livewire.crm.payments.show', [
            'isConfirmed' => $this->payment->status === PaymentStatus::Confirmed,
        ])->title($this->payment->number);
    }
}
