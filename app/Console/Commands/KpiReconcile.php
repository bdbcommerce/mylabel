<?php

namespace App\Console\Commands;

use App\Services\Documents\TransitionNotAllowed;
use App\Services\Kpi\KpiPeriods;
use App\Services\Kpi\KpiReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kpi:reconcile {--all : Evaluate every delivered order and paid service-ticket invoice (go-live backfill)} {--start= : Set the KPI start month (YYYY-MM) first}')]
#[Description('Evaluate KPI ledger sources still marked dirty (runs every 15 minutes and before a month close)')]
class KpiReconcile extends Command
{
    /**
     * S15a review §5.2 / §5.3. --start sets the KPI start month (bank dates before it become opening rows that count
     * nowhere); --all is the go-live backfill. Both are safe to repeat.
     */
    public function handle(KpiReconciler $reconciler): int
    {
        $start = $this->option('start');

        if (is_string($start) && $start !== '') {
            try {
                KpiPeriods::setStartMonth($start);
            } catch (TransitionNotAllowed $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info("KPI start month: {$start}.");
        }

        if ($this->option('all') && KpiPeriods::startMonth() === null) {
            $this->warn('No KPI start month is set: every bank date counts (use --start=YYYY-MM at go-live).');
        }

        $result = $this->option('all') ? $reconciler->all() : $reconciler->dirty();
        $this->info("Evaluated {$result['evaluated']} source(s), {$result['written']} ledger row(s) written, {$result['failed']} failed.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
