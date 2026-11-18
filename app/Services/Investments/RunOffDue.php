<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentSettlementKind;
use App\Enums\StatusChangeSource;
use App\Models\ClientInvoice;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentSettlement;
use App\Services\Documents\StatusRecorder;

/**
 * §8.4: when the last open carry item of a run-off agreement clears (its sale fully paid, or written off), the final
 * run-off settlement is due at once instead of at the next quarter. Checked where an item can clear (an invoice
 * becomes paid through an allocation, a write-off is approved) and daily as a backstop
 * (investments:run-off-due). Only ever moves the date earlier, to today; logged.
 */
class RunOffDue
{
    public function __construct(private SettlementEstimator $estimator, private StatusRecorder $history) {}

    public function check(InvestmentAgreement $agreement): bool
    {
        if ($agreement->status !== InvestmentAgreementStatus::RunOff
            || ($agreement->run_off_next_settlement_on !== null && ! $agreement->run_off_next_settlement_on->gt(today()))) {
            return false;
        }

        $probe = new InvestmentSettlement(['kind' => InvestmentSettlementKind::RunOff, 'cut_off_on' => today()->toDateString()]);
        $probe->id = 0;
        $probe->setRelation('agreement', $agreement);

        if (! $this->estimator->estimate($probe)['is_final']) {
            return false;
        }

        $old = $agreement->run_off_next_settlement_on;
        $agreement->forceFill(['run_off_next_settlement_on' => today()])->save();
        $this->history->event($agreement, $agreement->status, DocumentHistoryEvent::FinalSettlementDue, null, null, StatusChangeSource::System, [
            'old' => $old?->toDateString(), 'new' => today()->toDateString(),
        ]);

        return true;
    }

    /**
     * An invoice just became fully paid: the run-off agreements holding a pending sale of its delivery.
     */
    public function forInvoice(ClientInvoice $invoice): void
    {
        if ($invoice->delivery_id === null) {
            return;
        }

        InvestmentCarryItem::query()
            ->where('kind', InvestmentCarryKind::PendingSale)->where('status', InvestmentCarryStatus::Open)->whereNull('to_agreement_id')
            ->whereHas('deliveryItem', fn ($query) => $query->where('delivery_id', $invoice->delivery_id))
            ->pluck('from_agreement_id')->unique()
            ->each(fn (string $id) => ($agreement = InvestmentAgreement::query()->find($id)) !== null ? $this->check($agreement) : null);
    }
}
