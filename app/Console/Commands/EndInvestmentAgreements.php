<?php

namespace App\Console\Commands;

use App\Models\InvestmentAgreement;
use App\Services\Investments\InvestmentAgreementWorkflow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('investments:end-agreements')]
#[Description('End active investment agreements whose end date has passed (runs daily at 00:20)')]
class EndInvestmentAgreements extends Command
{
    /**
     * S12b review §2.1 "active → ended: ends_on passed": each agreement in its own transaction with a row lock,
     * history as system. The pool is frozen from then on; the settlement is Part B.
     */
    public function handle(InvestmentAgreementWorkflow $workflow): int
    {
        $ended = 0;

        InvestmentAgreement::query()
            ->endDue()
            ->select('id')
            ->lazyById()
            ->each(function (InvestmentAgreement $agreement) use ($workflow, &$ended): void {
                if ($workflow->endIfDue($agreement)) {
                    $ended++;
                }
            });

        $this->info("Ended {$ended} investment agreement(s).");

        return self::SUCCESS;
    }
}
