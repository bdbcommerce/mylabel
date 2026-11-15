<?php

namespace App\Livewire\Crm\Concerns;

use App\Enums\RefundReason;
use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\Refund;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\RefundCreditChanged;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * "Refund money…" (S11 spec §3.8), from the company's Moliya tab and the payment panel: one dialog with the amount
 * (prefilled with the whole credit), the reason (fixed list, text for "other"), and the bank account (radio cards; D5
 * accounts disabled with the reason). RefundWorkflow re-checks everything under the company lock; a credit that
 * changed meanwhile keeps the dialog open with the new figure. refunds.manage only.
 */
trait CreatesRefunds
{
    public bool $refundOpen = false;

    #[Locked]
    public ?int $refundCompanyId = null;

    /** @var array{amount: string, reason_code: string, reason_text: string, bank_account_id: string} */
    public array $refundForm = ['amount' => '', 'reason_code' => '', 'reason_text' => '', 'bank_account_id' => ''];

    #[Locked]
    public ?float $refundCredit = null;

    public ?string $refundError = null;

    public function openRefund(int $companyId): void
    {
        $company = Company::withTrashed()->findOrFail($companyId);
        $this->authorize('create', [Refund::class, $company]);

        $this->refundCompanyId = $company->id;
        $this->refundCredit = CreditPosition::credit($company->id);
        $default = $this->refundAccounts->first(fn (array $row): bool => $row['refusal'] === null);
        $this->refundForm = [
            'amount' => $this->refundCredit > 0 ? (string) (int) $this->refundCredit : '',
            'reason_code' => RefundReason::Overpayment->value,
            'reason_text' => '',
            'bank_account_id' => $default === null ? '' : (string) $default['account']->id,
        ];
        $this->refundError = null;
        $this->resetErrorBag('refundForm');
        $this->refundOpen = true;
    }

    public function closeRefund(): void
    {
        $this->refundOpen = false;
        $this->refundError = null;
    }

    /**
     * The company's bank accounts with the D5 refusal for this user, default first.
     *
     * @return Collection<int, array{account: CompanyBankAccount, refusal: ?string}>
     */
    #[Computed]
    public function refundAccounts(): Collection
    {
        if ($this->refundCompanyId === null) {
            return collect();
        }

        return CompanyBankAccount::query()->where('company_id', $this->refundCompanyId)->orderByDesc('is_default')->orderBy('id')->get()
            ->map(fn (CompanyBankAccount $account): array => ['account' => $account, 'refusal' => RefundWorkflow::accountRefusal($account, auth()->user())]);
    }

    public function createRefund(RefundWorkflow $workflow): void
    {
        $company = Company::withTrashed()->findOrFail($this->refundCompanyId);
        $this->authorize('create', [Refund::class, $company]);
        $this->refundError = null;

        try {
            $refund = $workflow->create($company, auth()->user(), [...$this->refundForm, 'expected_credit' => $this->refundCredit]);
        } catch (RefundCreditChanged $exception) {
            $this->refundCredit = $exception->credit;
            $this->refundError = $exception->getMessage();

            return;
        } catch (TransitionNotAllowed $exception) {
            $this->refundError = $exception->getMessage();

            return;
        }

        $this->refundOpen = false;
        session()->flash('status', __('refunds.flash.created', ['number' => $refund->number]));
        $this->redirectRoute('crm.refunds.show', $refund);
    }
}
