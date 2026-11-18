<?php

namespace App\Console\Commands;

use App\Enums\InvestmentAgreementStatus;
use App\Models\InvestmentAgreement;
use App\Services\Investments\RunOffDue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('investments:run-off-due')]
#[Description('Make the final settlement of run-off agreements with nothing left open due today (runs daily at 00:25)')]
class InvestmentRunOffDue extends Command
{
    /**
     * Backstop for S12b §8.4 (the allocation and write-off paths check at once): every run-off agreement whose next
     * settlement is still in the future and whose estimate today leaves nothing open.
     */
    public function handle(RunOffDue $runOffDue): int
    {
        $due = 0;

        InvestmentAgreement::query()
            ->where('status', InvestmentAgreementStatus::RunOff)
            ->where('run_off_next_settlement_on', '>', today()->toDateString())
            ->select('id')
            ->lazyById()
            ->each(function (InvestmentAgreement $agreement) use ($runOffDue, &$due): void {
                DB::transaction(function () use ($agreement, $runOffDue, &$due): void {
                    $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->first();

                    if ($locked !== null && $runOffDue->check($locked)) {
                        $due++;
                    }
                });
            });

        $this->info("Final settlement due for {$due} run-off agreement(s).");

        return self::SUCCESS;
    }
}
