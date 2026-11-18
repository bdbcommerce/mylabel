<?php

namespace App\Livewire\Crm\Investments;

use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentPayoutType;
use App\Enums\PaymentDirection;
use App\Enums\PaymentStatus;
use App\Livewire\Crm\Investments\Concerns\RunsInvestmentActions;
use App\Models\InvestmentPayout;
use App\Models\Payment;
use App\Services\Investments\InvestmentPayoutWorkflow;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/investments/payouts (S12b spec §3.5, Q9): status chips and a type select; a row opens the quick view ?payout=
 * (amounts, bank snapshot, linked 1C payment, history, commands: approve (admin, not own request), cancel, link an
 * outgoing 1C payment of the investor (finance)). "Paid" is never a button: only a 1C payment makes it paid.
 */
#[Layout('layouts::crm')]
class Payouts extends Component
{
    use RunsInvestmentActions, WithPagination;

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(as: 'payout', except: '')]
    public string $payoutId = '';

    public function mount(): void
    {
        $this->guardInvestments();
    }

    public function filterByStatus(string $status): void
    {
        $this->status = InvestmentPayoutStatus::tryFrom($status)?->value ?? '';
        $this->resetPage();
    }

    public function open(string $id): void
    {
        $this->payoutId = $id;
    }

    public function close(): void
    {
        $this->payoutId = '';
    }

    #[Computed]
    public function payout(): ?InvestmentPayout
    {
        return $this->payoutId === '' ? null : InvestmentPayout::query()->with([
            'agreement:id,number,company_id', 'company:id,legal_name,short_name', 'creator:id,name', 'payment',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ])->find($this->payoutId);
    }

    /**
     * Outgoing confirmed UZS payments of the investor not linked to anything (link candidates).
     *
     * @return Collection<int, Payment>
     */
    #[Computed]
    public function linkablePayments(): Collection
    {
        $payout = $this->payout;

        if ($payout === null) {
            return collect();
        }

        return Payment::query()->where('company_id', $payout->company_id)->where('direction', PaymentDirection::Outgoing)
            ->where('status', PaymentStatus::Confirmed)->where('currency', 'UZS')->whereNull('investment_agreement_id')
            ->whereDoesntHave('refund')->latest('paid_at')->limit(30)->get();
    }

    public function approve(InvestmentPayoutWorkflow $workflow): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.payout_approved'), fn () => $workflow->approve($this->payout, auth()->user())));
    }

    public function cancel(InvestmentPayoutWorkflow $workflow, string $reason = ''): ?string
    {
        return $this->attempt(fn (): string => tap(__('investments_ui.flash.payout_cancelled'), fn () => $workflow->cancel($this->payout, auth()->user(), $reason)));
    }

    public function linkPayment(InvestmentPayoutWorkflow $workflow, string $paymentId = ''): ?string
    {
        $payment = $this->linkablePayments->firstWhere('id', $paymentId);

        if ($payment === null) {
            return __('investments_ui.payout.pick_payment');
        }

        return $this->attempt(fn (): string => tap(__('investments_ui.flash.payout_paid'), fn () => $workflow->linkPayment($this->payout, $payment, auth()->user())));
    }

    protected function afterInvestmentAction(): void
    {
        unset($this->payout, $this->payouts, $this->linkablePayments);
    }

    /**
     * @return LengthAwarePaginator<int, InvestmentPayout>
     */
    #[Computed]
    public function payouts(): LengthAwarePaginator
    {
        return InvestmentPayout::query()
            ->with(['agreement:id,number', 'company:id,legal_name,short_name', 'payment:id,number,external_1c_number'])
            ->when(InvestmentPayoutStatus::tryFrom($this->status), fn (Builder $query, InvestmentPayoutStatus $status) => $query->where('status', $status))
            ->when(InvestmentPayoutType::tryFrom($this->type), fn (Builder $query, InvestmentPayoutType $type) => $query->where('type', $type))
            ->when($this->status === InvestmentPayoutStatus::Requested->value, fn (Builder $query) => $query->oldest(), fn (Builder $query) => $query->latest())
            ->orderByDesc('id')
            ->paginate(20);
    }

    public function render(): View
    {
        return view('livewire.crm.investments.payouts')->title(__('investments_ui.subnav.payouts'));
    }
}
