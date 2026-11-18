<?php

namespace App\Livewire\Crm\Investments;

use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\InvestmentSettlementStatus;
use App\Livewire\Crm\Investments\Concerns\RunsInvestmentActions;
use App\Models\CompanyBankAccount;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\User;
use App\Services\Investments\InvestmentAccounts;
use App\Services\Investments\InvestmentAgreementWorkflow;
use App\Services\Investments\InvestmentFigures;
use App\Services\Investments\InvestmentPayoutWorkflow;
use App\Services\Investments\InvestmentSettlementWorkflow;
use App\Services\Payments\RefundWorkflow;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * One investment agreement (S12b spec §3.2) on x-crm.document-page. Left: pool POs (landed cost, lock once a receipt
 * is approved), contributions, carry-in and carry-out; a draft shows its edit form instead. Panel: commands by state
 * (§3.2 table), details, chain, principal bar, loss balance, settlements, payouts, notes, history; payout request and
 * the scan. Every command goes through the S12b services (authorised and re-checked under lock).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use RunsInvestmentActions, WithFileUploads;

    #[Locked]
    public string $agreementId;

    /** @var array<string, mixed> */
    public array $form = [];

    public string $newEndsOn = '';

    /** @var TemporaryUploadedFile|null */
    #[Validate('nullable|file|max:10240')]
    public $scan = null;

    public string $payoutType = 'profit_share';

    public string $payoutAmount = '';

    public string $payoutTax = '';

    public string $payoutAccount = '';

    public string $payoutNote = '';

    public const FIELDS = ['language', 'contact_user_id', 'committed_amount', 'profit_share_pct', 'starts_on', 'ends_on', 'principal_terms', 'paper_number', 'signed_on', 'investor_note', 'internal_note'];

    public function mount(InvestmentAgreement $agreement): void
    {
        $this->guardInvestments();
        $this->authorize('view', $agreement);
        $this->agreementId = $agreement->id;
        $this->notice = session('status');
        $this->fillForm();
    }

    #[Computed]
    public function agreement(): InvestmentAgreement
    {
        return InvestmentAgreement::query()->with([
            'company', 'contact:id,name', 'creator:id,name', 'submitter:id,name', 'activator:id,name', 'renewedFrom:id,number', 'renewal:id,number,status,renewed_from_id',
            'purchaseOrders.company:id,legal_name,short_name', 'contributions.payment:id,number,external_1c_number,paid_at', 'contributions.rolloverPayout:id,number',
            'settlements', 'payouts', 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ])->findOrFail($this->agreementId);
    }

    /**
     * @return Collection<int, InvestmentCarryItem>
     */
    #[Computed]
    public function carryIn(): Collection
    {
        return InvestmentCarryItem::query()->where('to_agreement_id', $this->agreementId)->with('product:id,name,sku')->orderBy('id')->get();
    }

    /**
     * @return Collection<int, InvestmentCarryItem>
     */
    #[Computed]
    public function carryOut(): Collection
    {
        return InvestmentCarryItem::query()->where('from_agreement_id', $this->agreementId)->whereNotNull('created_in_settlement_id')
            ->with(['product:id,name,sku', 'toAgreement:id,number'])->orderBy('id')->get();
    }

    /**
     * @return Collection<int, CompanyBankAccount>
     */
    #[Computed]
    public function bankAccounts(): Collection
    {
        return CompanyBankAccount::query()->where('company_id', $this->agreement->company_id)->orderByDesc('is_default')->orderBy('id')->get();
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function contacts(): Collection
    {
        return $this->agreement->company->contacts()->orderBy('name')->get(['users.id', 'users.name']);
    }

    /**
     * @return array{profit: float, principal: float}
     */
    #[Computed]
    public function caps(): array
    {
        return ['profit' => InvestmentAccounts::profitCap($this->agreement), 'principal' => InvestmentAccounts::principalCap($this->agreement)];
    }

    public function saveDraft(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(function () use ($workflow): string {
            $workflow->update($this->agreement, auth()->user(), collect($this->form)->only(self::FIELDS)->all());

            return __('investments_ui.flash.saved');
        });
    }

    public function submit(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.submitted'), fn () => $workflow->submit($this->agreement, auth()->user())));
    }

    public function withdraw(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.withdrawn'), fn () => $workflow->withdraw($this->agreement, auth()->user())));
    }

    public function returnToDraft(InvestmentAgreementWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.returned'), fn () => $workflow->returnToDraft($this->agreement, auth()->user(), $reason)));
    }

    public function activate(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.activated'), fn () => $workflow->activate($this->agreement, auth()->user())));
    }

    public function amendEndDate(InvestmentAgreementWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.saved'), fn () => $workflow->amendEndDate($this->agreement, auth()->user(), $this->newEndsOn, $reason)));
    }

    public function endEarly(InvestmentAgreementWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.ended'), fn () => $workflow->endEarly($this->agreement, auth()->user(), $reason)));
    }

    public function cancelAgreement(InvestmentAgreementWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.cancelled'), fn () => $workflow->cancel($this->agreement, auth()->user(), $reason)));
    }

    public function deleteDraft(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(function () use ($workflow): void {
            $workflow->delete($this->agreement, auth()->user());
            session()->flash('status', __('investments_ui.flash.deleted'));
            $this->redirectRoute('crm.investments', navigate: false);
        });
    }

    public function renew(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(function () use ($workflow): void {
            $renewal = $workflow->renew($this->agreement, auth()->user());
            session()->flash('status', __('investments_ui.flash.renewed'));
            $this->redirectRoute('crm.investments.show', $renewal, navigate: false);
        });
    }

    public function saveScan(InvestmentAgreementWorkflow $workflow): ?string
    {
        $this->validateOnly('scan');

        if ($this->scan === null) {
            return null;
        }

        return $this->attempt(function () use ($workflow): string {
            $workflow->uploadScan($this->agreement, auth()->user(), $this->scan);
            $this->scan = null;

            return __('investments_ui.flash.file_saved');
        });
    }

    public function removeScan(InvestmentAgreementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.file_removed'), fn () => $workflow->removeScan($this->agreement, auth()->user())));
    }

    public function startSettlement(InvestmentSettlementWorkflow $settlements): ?string
    {
        return $this->attempt(function () use ($settlements): void {
            $settlement = $settlements->start($this->agreement, auth()->user());
            $this->redirectRoute('crm.investments.settlements.show', ['agreement' => $this->agreementId, 'settlement' => $settlement->id], navigate: false);
        });
    }

    public function skipQuarter(InvestmentSettlementWorkflow $settlements): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.skipped'), fn () => $settlements->skipQuarter($this->agreement, auth()->user())));
    }

    public function moveCarryOver(InvestmentSettlementWorkflow $settlements): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.moved'), fn () => $settlements->moveCarryOver($this->agreement, auth()->user())));
    }

    public function endRunOff(InvestmentSettlementWorkflow $settlements, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.run_off_ended'), fn () => $settlements->endRunOffByAgreement($this->agreement, auth()->user(), $reason)));
    }

    public function requestPayout(InvestmentPayoutWorkflow $payouts): ?string
    {
        return $this->attempt(function () use ($payouts): string {
            $payouts->request($this->agreement, auth()->user(), [
                'type' => $this->payoutType, 'amount' => $this->payoutAmount, 'tax_withheld' => $this->payoutTax,
                'company_bank_account_id' => $this->payoutAccount, 'notes' => $this->payoutNote,
            ]);
            $this->reset('payoutAmount', 'payoutTax', 'payoutNote');

            return __('investments_ui.flash.payout_requested');
        });
    }

    /**
     * Accounts the requester may not use now (D5: changed by them in the last 30 days), with the reason.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function lockedAccounts(): array
    {
        return $this->bankAccounts->mapWithKeys(fn (CompanyBankAccount $account): array => [$account->id => RefundWorkflow::accountRefusal($account, auth()->user())])
            ->filter()->all();
    }

    /**
     * Why Cancel would be refused (shown on the disabled button; the workflow re-checks under lock).
     */
    private function cancelRefusal(InvestmentAgreement $agreement): ?string
    {
        return match (true) {
            $agreement->contributions()->active()->exists() => __('investments.errors.cancel_has_contributions'),
            $agreement->carryIn()->exists() => __('investments.errors.cancel_has_carry_in'),
            GoodsReceipt::query()->whereIn('purchase_order_id', $agreement->purchaseOrders()->select('id'))
                ->where('status', '!=', GoodsReceiptStatus::Cancelled)->exists() => __('investments_ui.actions.cancel_has_receipts'),
            default => null,
        };
    }

    protected function afterInvestmentAction(): void
    {
        unset($this->agreement, $this->carryIn, $this->carryOut, $this->caps);
        $this->fillForm();
    }

    private function fillForm(): void
    {
        $agreement = InvestmentAgreement::query()->findOrFail($this->agreementId);
        $this->form = [
            'language' => $agreement->language,
            'contact_user_id' => (string) ($agreement->contact_user_id ?? ''),
            'committed_amount' => $agreement->committed_amount === null ? '' : (string) (int) $agreement->committed_amount,
            'profit_share_pct' => rtrim(rtrim(number_format((float) $agreement->profit_share_pct, 2, ',', ''), '0'), ','),
            'starts_on' => $agreement->starts_on?->toDateString() ?? '',
            'ends_on' => $agreement->ends_on?->toDateString() ?? '',
            'principal_terms' => $agreement->principal_terms->value,
            'paper_number' => (string) $agreement->paper_number,
            'signed_on' => $agreement->signed_on?->toDateString() ?? '',
            'investor_note' => (string) $agreement->investor_note,
            'internal_note' => (string) $agreement->internal_note,
        ];
        $this->newEndsOn = $agreement->ends_on?->toDateString() ?? '';
    }

    public function render(InvestmentFigures $figures): View
    {
        $agreement = $this->agreement;

        return view('livewire.crm.investments.show', [
            'agreement' => $agreement,
            'figures' => $figures,
            'principal' => InvestmentFigures::principal($agreement),
            'lossBalance' => InvestmentFigures::lossBalance($agreement->chainRootId()),
            'chain' => InvestmentFigures::chain($agreement),
            'openSettlement' => $agreement->settlements->first(fn ($settlement) => $settlement->status !== InvestmentSettlementStatus::Approved),
            'pool' => $figures->poolCost($agreement),
            'scanFile' => InvestmentAgreementWorkflow::scanOf($agreement),
            'payoutTypes' => [InvestmentPayoutType::ProfitShare, InvestmentPayoutType::PrincipalReturn],
            'openStatus' => InvestmentCarryStatus::Open,
            'cancelRefusal' => $this->cancelRefusal($agreement),
        ])->title($agreement->number);
    }
}
