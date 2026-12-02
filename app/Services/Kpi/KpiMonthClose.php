<?php

namespace App\Services\Kpi;

use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\PaymentDirection;
use App\Enums\PaymentReviewFlag;
use App\Enums\PaymentStatus;
use App\Models\IntegrationLog;
use App\Models\KpiEntry;
use App\Models\KpiMonth;
use App\Models\Payment;
use App\Models\User;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\TransitionNotAllowed;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * KPI month close (S15a review §3.3, §6): kpi.close (finance, admin). A month closes only after it ended, in order
 * (every earlier month from the start month closed first), once, irreversibly. A full reconcile runs first; the
 * warnings (never blocks) and the per person / KPI figures are frozen on the month row. Segregation of duties: a user
 * with own counted rows in the month may not close it, unless they are the only user who can close (flag self_closed).
 */
class KpiMonthClose
{
    public function __construct(private KpiReconciler $reconciler, private KpiScoring $scoring, private InvoiceBilling $billing, private KpiTicketMix $ticketMix) {}

    /**
     * Months that ended and still wait for a close (from the first KPI month), with the late flag (past working day 5
     * of the next month): the nav badge data, for kpi.close only.
     *
     * @return array{count: int, periods: list<string>, late: bool}
     */
    public function pending(User $viewer): array
    {
        if (! $viewer->can('kpi.close')) {
            return ['count' => 0, 'periods' => [], 'late' => false];
        }

        $first = KpiPeriods::firstPeriod();
        $last = KpiPeriods::previous(KpiPeriods::current());

        if ($first === null || $first > $last) {
            return ['count' => 0, 'periods' => [], 'late' => false];
        }

        $closed = KpiMonth::query()->whereNotNull('closed_at')->pluck('period')->all();
        $periods = array_values(array_filter(KpiPeriods::range($first, $last), fn (string $period): bool => ! in_array($period, $closed, true)));

        return [
            'count' => count($periods),
            'periods' => $periods,
            'late' => collect($periods)->contains(fn (string $period): bool => today()->gt(KpiPeriods::closeDeadline($period))),
        ];
    }

    /**
     * State of a month for the screens: open / ended (waiting for a close) / closed.
     */
    public static function state(string $period): string
    {
        return match (true) {
            KpiPeriods::isClosed($period) => 'closed',
            KpiPeriods::hasEnded($period) => 'ended',
            default => 'open',
        };
    }

    /**
     * Why $actor can't close $period now (null = may close). Checked again under the lock in close().
     */
    public function refusal(string $period, User $actor): ?string
    {
        if (! $actor->can('kpi.close')) {
            return __('kpi.errors.close_forbidden');
        }

        if (! KpiPeriods::isValid($period)) {
            return __('kpi.errors.bad_period');
        }

        if (KpiPeriods::isBeforeStart($period) || KpiMonth::query()->where('period', $period)->whereNotNull('closed_at')->exists()) {
            return __('kpi.errors.already_closed', ['period' => $period]);
        }

        if (! KpiPeriods::hasEnded($period)) {
            return __('kpi.errors.not_ended', ['period' => $period]);
        }

        $earlier = $this->earliestOpenBefore($period);

        if ($earlier !== null) {
            return __('kpi.errors.close_earlier_first', ['period' => $earlier]);
        }

        if ($this->hasOwnRows($period, $actor) && ! $this->isSoleCloser($actor)) {
            return __('kpi.errors.own_rows');
        }

        return null;
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function close(string $period, User $actor): KpiMonth
    {
        Gate::forUser($actor)->authorize('close', KpiMonth::class);

        if (($refusal = $this->refusal($period, $actor)) !== null) {
            throw new TransitionNotAllowed($refusal);
        }

        // Review §3.3: everything marked dirty is counted before the month is frozen.
        $this->reconciler->dirty();
        $warnings = $this->warnings($period);

        return DB::transaction(function () use ($period, $actor, $warnings): KpiMonth {
            KpiPeriods::ensure($period);
            $month = KpiMonth::query()->where('period', $period)->lockForUpdate()->firstOrFail();

            if ($month->isClosed()) {
                throw new TransitionNotAllowed(__('kpi.errors.already_closed', ['period' => $period]));
            }

            if (($refusal = $this->refusal($period, $actor)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $selfClosed = $this->hasOwnRows($period, $actor);
            // Frozen (spec §10 A7): figures, plans, effective weights, each person's roles at closing, the ticket mix
            // and the warnings shown at closing.
            $snapshot = $this->scoring->compute($period);
            $snapshot['closed'] = true;
            $snapshot['closed_at'] = now()->toIso8601String();
            $snapshot['ticket_mix'] = $this->ticketMix->compute($period);
            $snapshot['warnings'] = $warnings;
            $snapshot['deadline'] = KpiPeriods::closeDeadline($period)->toDateString();
            $snapshot['on_time'] = today()->lte(KpiPeriods::closeDeadline($period));

            $month->forceFill([
                'closed_at' => now(),
                'closed_by' => $actor->id,
                'self_closed' => $selfClosed,
                'snapshot' => $snapshot,
                'warnings' => $warnings,
            ])->save();

            return $month;
        });
    }

    /**
     * The non-blocking warnings shown before closing (review §3.3): payments bank-dated in the month that are
     * unallocated / of an unknown payer / need review / held as "Investor toʻlovimi?"; "To be invoiced" items completed
     * in the month; ledger rows the credited user caused themselves; the last successful 1C payments import.
     *
     * @return array<string, mixed>
     */
    public function warnings(string $period): array
    {
        [$from, $to] = [KpiPeriods::start($period), KpiPeriods::end($period)];
        $incoming = fn (): Builder => Payment::query()->where('direction', PaymentDirection::Incoming)
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $to);
        $count = fn (Builder $query): array => ['count' => (clone $query)->count(), 'amount' => (float) (clone $query)->sum('amount')];

        $toInvoice = $this->billing->queue()->filter(fn (array $row): bool => $row['completed_at'] instanceof CarbonInterface
            && $row['completed_at']->gte($from) && $row['completed_at']->lt($to));
        $lastImport = IntegrationLog::query()->where('operation', OneCSyncType::Payments->operation())
            ->where('status', IntegrationLogStatus::Success)->max('finished_at');

        return [
            'unallocated' => [
                'count' => $incoming()->where('status', PaymentStatus::Confirmed)->whereNotNull('company_id')->whereNull('investment_agreement_id')
                    ->whereNull('review_flag')->where('unallocated_amount', '>', 0)->count(),
                'amount' => (float) $incoming()->where('status', PaymentStatus::Confirmed)->whereNotNull('company_id')->whereNull('investment_agreement_id')
                    ->whereNull('review_flag')->where('unallocated_amount', '>', 0)->sum('unallocated_amount'),
            ],
            'unknown_payer' => $count($incoming()->whereNull('company_id')->where('status', '!=', PaymentStatus::Cancelled)),
            'needs_review' => $count($incoming()->whereNotNull('review_flag')
                ->whereNotIn('review_flag', [PaymentReviewFlag::UnknownCompany->value, PaymentReviewFlag::InvestorPayment->value])),
            'investor_held' => $count($incoming()->where('review_flag', PaymentReviewFlag::InvestorPayment)),
            'to_invoice' => ['count' => $toInvoice->count(), 'amount' => (float) $toInvoice->sum('estimate')],
            'self_caused' => ['count' => KpiEntry::query()->counted()->where('period', $period)->where('self_caused', true)->count()],
            // People with a measure (a fact or a role measure) but no plan: they get no score this month.
            'no_plan' => collect($this->scoring->compute($period)['people'])
                ->filter(fn (array $person): bool => collect($person['kpis'])->contains(fn (array $kpi): bool => $kpi['plan'] === null))
                ->map(fn (array $person): array => ['user_id' => $person['user_id'], 'name' => $person['name'],
                    'codes' => array_keys(array_filter($person['kpis'], fn (array $kpi): bool => $kpi['plan'] === null))])
                ->values()->all(),
            'payments_import' => [
                'last_success_at' => $lastImport !== null ? (string) $lastImport : null,
                'stale' => $lastImport === null || now()->diffInHours($lastImport, true) > (float) config('crm.kpi.import_stale_hours', 3),
            ],
        ];
    }

    /**
     * The earliest month before $period (from the first KPI month) that is still open, or null.
     */
    public function earliestOpenBefore(string $period): ?string
    {
        $first = KpiPeriods::firstPeriod();

        if ($first === null || $first >= $period) {
            return null;
        }

        $closed = KpiMonth::query()->whereNotNull('closed_at')->where('period', '>=', $first)->where('period', '<', $period)->pluck('period')->all();

        foreach (KpiPeriods::range($first, KpiPeriods::previous($period)) as $earlier) {
            if (! in_array($earlier, $closed, true)) {
                return $earlier;
            }
        }

        return null;
    }

    private function hasOwnRows(string $period, User $actor): bool
    {
        return KpiEntry::query()->counted()->where('period', $period)->where('user_id', $actor->id)->exists();
    }

    /**
     * Only one user can close months (holds kpi.close through a role or directly).
     */
    private function isSoleCloser(User $actor): bool
    {
        $closers = User::permission('kpi.close')->pluck('id');

        return $closers->count() === 1 && (int) $closers->first() === $actor->id;
    }
}
