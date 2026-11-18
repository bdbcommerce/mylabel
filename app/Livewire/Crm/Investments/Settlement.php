<?php

namespace App\Livewire\Crm\Investments;

use App\Enums\InvestmentSettlementStatus;
use App\Livewire\Crm\Investments\Concerns\RunsInvestmentActions;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentSettlement;
use App\Models\Product;
use App\Services\Investments\InvestmentFiles;
use App\Services\Investments\InvestmentSettlementWorkflow;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * A settlement (S12b spec §3.3, its own page): 1 · the CRM estimate (taxminiy) → 2 · finance's figures (other costs,
 * profit tax, the final after-tax result, a note, an optional source file) → 3 · the investor's share with the chain's
 * loss ledger → 4 · principal → pending sales (client credit flagged) → recognised sales → carry-out. Draft: Recompute
 * (button, not live), Save (Ctrl/⌘+S), Confirm ("Yakunlash"). Confirmed: the admin sends it back or approves.
 * Approved: read-only, Reopen (admin). Finance's figures are never edited by the admin (B7).
 */
#[Layout('layouts::crm')]
class Settlement extends Component
{
    use RunsInvestmentActions, WithFileUploads;

    #[Locked]
    public string $agreementId;

    #[Locked]
    public int $settlementId;

    public string $otherCosts = '';

    public string $profitTax = '';

    public string $finalProfit = '';

    public string $financeNote = '';

    /** @var TemporaryUploadedFile|null */
    #[Validate('nullable|file|max:10240')]
    public $sourceFile = null;

    public function mount(InvestmentAgreement $agreement, InvestmentSettlement $settlement): void
    {
        $this->guardInvestments();
        abort_unless($settlement->investment_agreement_id === $agreement->id, 404);
        $this->authorize('view', $settlement);
        $this->agreementId = $agreement->id;
        $this->settlementId = $settlement->id;
        $this->fillInputs();
    }

    #[Computed]
    public function settlement(): InvestmentSettlement
    {
        return InvestmentSettlement::query()->with(['agreement.company', 'lines.product:id,name,sku', 'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id')])
            ->findOrFail($this->settlementId);
    }

    public function recompute(InvestmentSettlementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.recomputed'), fn () => $workflow->recompute($this->settlement, auth()->user())));
    }

    public function saveInputs(InvestmentSettlementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.saved'), fn () => $workflow->saveInputs($this->settlement, auth()->user(), [
            'other_costs' => $this->otherCosts, 'profit_tax' => $this->profitTax, 'final_profit' => $this->finalProfit, 'finance_note' => $this->financeNote,
        ])));
    }

    /**
     * "Qoʻyish" (Q5): fill the final result with margin − other costs − tax.
     */
    public function useComputed(): void
    {
        $this->finalProfit = (string) (int) $this->computedResult();
    }

    public function computedResult(): float
    {
        $parse = fn (string $value): float => (float) preg_replace('/[^\d-]/u', '', str_replace('−', '-', $value));

        return (float) $this->settlement->gross_margin - $parse($this->otherCosts) - $parse($this->profitTax);
    }

    public function confirm(InvestmentSettlementWorkflow $workflow): ?string
    {
        if (($error = $this->saveInputs($workflow)) !== null) {
            return $error;
        }

        return $this->attempt(fn (): string => tap(__('investments_ui.flash.confirmed'), fn () => $workflow->confirm($this->settlement, auth()->user())));
    }

    public function sendBack(InvestmentSettlementWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.sent_back'), fn () => $workflow->sendBack($this->settlement, auth()->user(), $reason)));
    }

    public function approve(InvestmentSettlementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.approved'), fn () => $workflow->approve($this->settlement, auth()->user())));
    }

    public function reopen(InvestmentSettlementWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.reopened'), fn () => $workflow->reopen($this->settlement, auth()->user(), $reason)));
    }

    public function saveSourceFile(InvestmentSettlementWorkflow $workflow): ?string
    {
        $this->validateOnly('sourceFile');

        if ($this->sourceFile === null) {
            return null;
        }

        return $this->attempt(function () use ($workflow): string {
            $workflow->uploadFile($this->settlement, auth()->user(), $this->sourceFile);
            $this->sourceFile = null;

            return __('investments_ui.flash.file_saved');
        });
    }

    public function removeSourceFile(InvestmentSettlementWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.file_removed'), fn () => $workflow->removeFile($this->settlement, auth()->user())));
    }

    protected function afterInvestmentAction(): void
    {
        unset($this->settlement);
        $this->fillInputs();
    }

    private function fillInputs(): void
    {
        $settlement = InvestmentSettlement::query()->findOrFail($this->settlementId);
        $whole = fn ($value): string => $value === null ? '' : (string) (int) round((float) $value);
        $this->otherCosts = $whole($settlement->other_costs);
        $this->profitTax = $whole($settlement->profit_tax);
        $this->finalProfit = $whole($settlement->final_profit);
        $this->financeNote = (string) $settlement->finance_note;
    }

    public function render(InvestmentSettlementWorkflow $workflow): View
    {
        $settlement = $this->settlement;
        $snapshot = (array) $settlement->snapshot;
        $products = Product::withTrashed()->whereIn('id', collect([...($snapshot['pending'] ?? []), ...($snapshot['unsold'] ?? [])])->pluck('product_id')->unique())->pluck('name', 'id');

        return view('livewire.crm.investments.settlement', [
            'settlement' => $settlement,
            'agreement' => $settlement->agreement,
            'snapshot' => $snapshot,
            'products' => $products,
            'draft' => $settlement->status === InvestmentSettlementStatus::Draft,
            'reopenRefusal' => $settlement->status === InvestmentSettlementStatus::Approved ? $workflow->reopenRefusal($settlement) : null,
            // Not "sourceFile": that name is the upload property (QA M1).
            'savedSourceFile' => InvestmentFiles::fileOf($settlement),
            'computed' => $this->computedResult(),
            'earlierOpen' => InvestmentSettlement::query()->where('chain_root_id', $settlement->chain_root_id)->where('id', '<', $settlement->id)
                ->where('status', '!=', InvestmentSettlementStatus::Approved)->with('agreement:id,number')->first()?->agreement?->number,
            'invoices' => ClientInvoice::query()->whereIn('id', collect($snapshot['pending'] ?? [])->pluck('client_invoice_id')->filter())->get()->keyBy('id'),
            'clients' => Company::withTrashed()->whereIn('id', collect($snapshot['pending'] ?? [])->pluck('company_id')->filter())->get()->keyBy('id'),
        ])->title($settlement->agreement->number.' · '.$settlement->kind->label());
    }
}
