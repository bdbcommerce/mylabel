<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentCarryKind;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentPayoutStatus;
use App\Enums\InvestmentSettlementKind;
use App\Enums\InvestmentSettlementLineKind;
use App\Enums\InvestmentSettlementStatus;
use App\Models\Attachment;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\InvestmentPayout;
use App\Models\InvestmentSettlement;
use App\Models\User;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Settlements (S12b review §2.1, §8.2–§8.9; spec §3.3, B3, B7):
 *  - Start: a period settlement once the agreement has ended, run-off settlements while it is in run-off (any time,
 *    due every 3 months from ends_on); one unapproved settlement per agreement at a time.
 *  - Draft (finance): the CRM estimate, recomputed on demand; finance's inputs (other costs, profit tax, the final
 *    after-tax result, a note). Confirm freezes the estimate (allocations as they are now) and the chain's loss ledger.
 *    An earlier unapproved settlement of the chain blocks it (§8.8 order).
 *  - Confirmed (admin): Send back with a comment, or Approve (never the confirming user, unless the sole admin:
 *    self_approved). Approval moves the carry-over to the renewal (draft or active) or keeps it in run-off, releases
 *    principal, makes the share payable, rolls free principal over when the terms say so, and derives "closed".
 *  - Reopen (admin, reason): only the chain's latest approved settlement, no payout against it, carry-out untouched.
 *  - Run-off: Skip quarter when nothing would be recognised; Move carry-over to a later renewal; End run-off by
 *    agreement with the investor (open items taken over at landed cost, tied principal released, no profit, no loss).
 */
class InvestmentSettlementWorkflow
{
    public function __construct(
        private StatusRecorder $history,
        private SettlementEstimator $estimator,
        private InvestmentAccounts $accounts,
    ) {}

    /**
     * @throws TransitionNotAllowed
     */
    public function start(InvestmentAgreement $agreement, User $actor): InvestmentSettlement
    {
        Gate::forUser($actor)->authorize('startSettlement', $agreement);

        return DB::transaction(function () use ($agreement, $actor): InvestmentSettlement {
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('startSettlement', $locked);

            if (($open = $locked->settlements()->where('status', '!=', InvestmentSettlementStatus::Approved)->first()) !== null) {
                return $open;
            }

            $isPeriod = $locked->status === InvestmentAgreementStatus::Ended;
            $previous = $locked->settlements()->where('status', InvestmentSettlementStatus::Approved)->latest('approved_at')->first();
            $cutOff = $isPeriod ? $locked->ends_on : today()->min($locked->run_off_next_settlement_on ?? today());

            $settlement = $locked->settlements()->create([
                'chain_root_id' => $locked->chainRootId(),
                'kind' => $isPeriod ? InvestmentSettlementKind::Period : InvestmentSettlementKind::RunOff,
                'status' => InvestmentSettlementStatus::Draft,
                'period_from' => $isPeriod ? $locked->starts_on : $previous?->cut_off_on->copy()->addDay() ?? $locked->ends_on->copy()->addDay(),
                'cut_off_on' => $isPeriod ? $cutOff : max($cutOff, $previous?->cut_off_on ?? $cutOff),
                'profit_share_pct' => $locked->profit_share_pct,
                'created_by' => $actor->id,
            ]);
            $this->history->record($settlement, null, InvestmentSettlementStatus::Draft, $actor);
            $this->compute($settlement);

            return $settlement->fresh();
        });
    }

    /**
     * "Qayta hisoblash" (draft only).
     */
    public function recompute(InvestmentSettlement $settlement, User $actor): InvestmentSettlement
    {
        return DB::transaction(function () use ($settlement, $actor): InvestmentSettlement {
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('update', $locked);
            $this->compute($locked);

            return $locked->fresh();
        });
    }

    /**
     * Finance's figures (G14): whole sums, the final result may be negative; absent keys keep their value.
     *
     * @param  array{other_costs?: mixed, profit_tax?: mixed, final_profit?: mixed, finance_note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function saveInputs(InvestmentSettlement $settlement, User $actor, array $data): InvestmentSettlement
    {
        return DB::transaction(function () use ($settlement, $actor, $data): InvestmentSettlement {
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('update', $locked);
            $fields = [];
            $errors = [];

            foreach (['other_costs' => false, 'profit_tax' => false, 'final_profit' => true] as $field => $signed) {
                if (array_key_exists($field, $data)) {
                    $value = InvestmentAccounts::parseSum($data[$field], $signed);
                    $value === false ? $errors[$field] = __('investments.errors.amount') : $fields[$field] = $value;
                }
            }

            if (array_key_exists('finance_note', $data)) {
                $note = trim((string) $data['finance_note']);
                mb_strlen($note) > 5000 ? $errors['finance_note'] = __('investments.errors.too_long', ['max' => 5000]) : $fields['finance_note'] = $note === '' ? null : $note;
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $locked->forceFill($fields)->save();

            return $locked;
        });
    }

    /**
     * Finance's optional source document (B9), while the settlement is a draft; replaces the previous one.
     *
     * @throws TransitionNotAllowed
     */
    public function uploadFile(InvestmentSettlement $settlement, User $actor, UploadedFile $file): Attachment
    {
        Gate::forUser($actor)->authorize('update', $settlement);
        InvestmentFiles::validate($file);

        return DB::transaction(function () use ($settlement, $actor, $file): Attachment {
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('update', $locked);

            return app(InvestmentFiles::class)->store($locked, $file, $actor);
        });
    }

    public function removeFile(InvestmentSettlement $settlement, User $actor): void
    {
        DB::transaction(function () use ($settlement, $actor): void {
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('update', $locked);
            app(InvestmentFiles::class)->remove($locked, $actor);
        });
    }

    /**
     * "Yakunlash" (finance): the estimate is recomputed and frozen, the loss ledger applied.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function confirm(InvestmentSettlement $settlement, User $actor): InvestmentSettlement
    {
        return DB::transaction(function () use ($settlement, $actor): InvestmentSettlement {
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('confirm', $locked);

            if ($locked->final_profit === null) {
                throw ValidationException::withMessages(['final_profit' => __('investments.errors.required')]);
            }

            $this->assertNoEarlierOpen($locked);
            $this->compute($locked);
            $this->applyLedger($locked->fresh());
            $locked->refresh()->forceFill(['status' => InvestmentSettlementStatus::Confirmed, 'confirmed_by' => $actor->id, 'confirmed_at' => now()])->save();
            $this->history->record($locked, InvestmentSettlementStatus::Draft, InvestmentSettlementStatus::Confirmed, $actor, null, null, [
                'share' => (float) $locked->investor_share, 'final_profit' => (float) $locked->final_profit,
            ]);

            return $locked;
        });
    }

    /**
     * The admin sends a confirmed settlement back to finance (B3, comment required; B7: never edits the figures).
     *
     * @throws ValidationException
     */
    public function sendBack(InvestmentSettlement $settlement, User $actor, string $comment): InvestmentSettlement
    {
        $comment = InvestmentAccounts::requiredText($comment, 'comment');

        return DB::transaction(function () use ($settlement, $actor, $comment): InvestmentSettlement {
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('sendBack', $locked);
            $locked->forceFill(['status' => InvestmentSettlementStatus::Draft, 'confirmed_by' => null, 'confirmed_at' => null])->save();
            $this->history->record($locked, InvestmentSettlementStatus::Confirmed, InvestmentSettlementStatus::Draft, $actor, $comment, null, null, DocumentHistoryEvent::Returned);

            return $locked;
        });
    }

    /**
     * Approve (admin ≠ confirming user, sole admin logged): carry-over, principal, share, run-off / settled, closed.
     *
     * @throws TransitionNotAllowed
     */
    public function approve(InvestmentSettlement $settlement, User $actor): InvestmentSettlement
    {
        $this->authorizeApprove($settlement, $actor);

        return DB::transaction(function () use ($settlement, $actor): InvestmentSettlement {
            $agreement = InvestmentAgreement::query()->whereKey($settlement->investment_agreement_id)->lockForUpdate()->firstOrFail();
            $locked = $this->lock($settlement);
            $this->authorizeApprove($locked, $actor);
            $this->assertNoEarlierOpen($locked);
            $this->applyLedger($locked);
            $locked->refresh();

            $snapshot = (array) $locked->snapshot;
            $renewal = $agreement->renewal()->whereIn('status', [InvestmentAgreementStatus::Draft, InvestmentAgreementStatus::Active])->first();
            $applied = $this->applyCarryOver($locked, $agreement, $snapshot, $renewal);
            $snapshot['applied'] = $applied;
            $snapshot['agreement_before'] = [
                'status' => $agreement->status->value,
                'run_off_next_settlement_on' => $agreement->run_off_next_settlement_on?->toDateString(),
            ];

            $self = (int) $locked->confirmed_by === $actor->id;
            $locked->forceFill([
                'status' => InvestmentSettlementStatus::Approved, 'approved_by' => $actor->id, 'approved_at' => now(),
                'self_approved' => $self, 'snapshot' => $snapshot, 'reopened_at' => null, 'reopened_by' => null, 'reopen_reason' => null,
            ])->save();
            $this->history->record($locked, InvestmentSettlementStatus::Confirmed, InvestmentSettlementStatus::Approved, $actor, null, null,
                array_filter(['share' => (float) $locked->investor_share, 'self_approved' => $self ?: null]), $self ? DocumentHistoryEvent::SelfApproved : DocumentHistoryEvent::Approved);

            $this->moveAgreementOn($agreement, $locked, $renewal !== null, $actor);
            $this->accounts->rollOver($agreement->fresh(), $actor);
            $this->accounts->deriveClosed($agreement->fresh());

            return $locked;
        });
    }

    /**
     * Reopen the chain's latest approved settlement (admin, reason): its carry-over changes are undone, the agreement
     * goes back to how it was, the settlement is a draft again. Refused once a payout was requested against it, its
     * carry-out was used, or the rolled-over principal was settled in the renewal.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function reopen(InvestmentSettlement $settlement, User $actor, string $reason): InvestmentSettlement
    {
        $reason = InvestmentAccounts::requiredText($reason, 'reason');
        Gate::forUser($actor)->authorize('reopen', $settlement);

        return DB::transaction(function () use ($settlement, $actor, $reason): InvestmentSettlement {
            $agreement = InvestmentAgreement::query()->whereKey($settlement->investment_agreement_id)->lockForUpdate()->firstOrFail();
            $locked = $this->lock($settlement);
            Gate::forUser($actor)->authorize('reopen', $locked);

            if (($refusal = $this->reopenRefusal($locked)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $snapshot = (array) $locked->snapshot;
            $this->undoCarryOver((array) ($snapshot['applied'] ?? []));
            $before = (array) ($snapshot['agreement_before'] ?? []);
            $from = $agreement->status;
            $agreement->forceFill([
                'status' => InvestmentAgreementStatus::from((string) ($before['status'] ?? $agreement->status->value)),
                'run_off_next_settlement_on' => $before['run_off_next_settlement_on'] ?? null,
                'closed_at' => null,
            ])->save();

            if ($from !== $agreement->status) {
                $this->history->record($agreement, $from, $agreement->status, $actor, $reason, null, ['settlement' => $locked->id]);
            }

            unset($snapshot['applied'], $snapshot['agreement_before']);
            $locked->forceFill([
                'status' => InvestmentSettlementStatus::Draft, 'approved_by' => null, 'approved_at' => null, 'self_approved' => false,
                'confirmed_by' => null, 'confirmed_at' => null, 'reopened_by' => $actor->id, 'reopened_at' => now(), 'reopen_reason' => $reason,
                'snapshot' => $snapshot, 'loss_lapsed' => 0,
            ])->save();
            $this->history->record($locked, InvestmentSettlementStatus::Approved, InvestmentSettlementStatus::Draft, $actor, $reason, null, null, DocumentHistoryEvent::Reopened);

            return $locked;
        });
    }

    /**
     * Why the settlement can't be reopened now (null = it can).
     */
    public function reopenRefusal(InvestmentSettlement $settlement): ?string
    {
        if ($settlement->status !== InvestmentSettlementStatus::Approved) {
            return __('investments.settlements.errors.not_approved');
        }

        $latest = InvestmentSettlement::query()->where('chain_root_id', $settlement->chain_root_id)
            ->where('status', InvestmentSettlementStatus::Approved)->orderByDesc('approved_at')->orderByDesc('id')->first();

        if ($latest?->id !== $settlement->id
            || InvestmentSettlement::query()->where('chain_root_id', $settlement->chain_root_id)->where('id', '>', $settlement->id)->exists()) {
            return __('investments.settlements.errors.not_latest');
        }

        if (InvestmentPayout::query()->where('investment_settlement_id', $settlement->id)->where('status', '!=', InvestmentPayoutStatus::Cancelled)->exists()) {
            return __('investments.settlements.errors.paid_out');
        }

        foreach ((array) (($settlement->snapshot ?? [])['applied'] ?? []) as $change) {
            if (in_array($change['op'], ['create', 'update'], true)) {
                $item = InvestmentCarryItem::query()->find($change['id']);

                if ($item !== null && $change['op'] === 'create' && ($item->status !== InvestmentCarryStatus::Open || $item->settled_in_id !== null || $item->writeoffs()->exists())) {
                    return __('investments.settlements.errors.carry_used');
                }

                if ($item !== null && $change['op'] === 'update' && ($change['after']['status'] ?? null) === InvestmentCarryStatus::Open->value
                    && ($item->status !== InvestmentCarryStatus::Open || $item->writeoffs()->exists())) {
                    return __('investments.settlements.errors.carry_used');
                }
            }

            if ($change['op'] === 'rollover' && InvestmentSettlement::query()->where('investment_agreement_id', $change['to_agreement_id'])->exists()) {
                return __('investments.settlements.errors.carry_used');
            }
        }

        return null;
    }

    /**
     * Run-off with nothing to recognise this quarter (Q14): no settlement row, the next date moves by 3 months, logged.
     *
     * @throws TransitionNotAllowed
     */
    public function skipQuarter(InvestmentAgreement $agreement, User $actor): InvestmentAgreement
    {
        Gate::forUser($actor)->authorize('skipQuarter', $agreement);

        return DB::transaction(function () use ($agreement, $actor): InvestmentAgreement {
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('skipQuarter', $locked);

            if ($locked->settlements()->where('status', '!=', InvestmentSettlementStatus::Approved)->exists()) {
                throw new TransitionNotAllowed(__('investments.settlements.errors.open_settlement'));
            }

            $probe = new InvestmentSettlement([
                'kind' => InvestmentSettlementKind::RunOff,
                'cut_off_on' => today()->toDateString(),
            ]);
            $probe->setRelation('agreement', $locked);
            $probe->id = 0;
            $plan = $this->estimator->estimate($probe);

            if ($plan['sales'] !== [] || $plan['writeoffs'] !== [] || $plan['recoveries'] !== []) {
                throw new TransitionNotAllowed(__('investments.settlements.errors.skip_has_sales'));
            }

            $old = $locked->run_off_next_settlement_on;
            $locked->forceFill(['run_off_next_settlement_on' => ($old ?? today())->copy()->addMonthsNoOverflow(3)])->save();
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::QuarterSkipped, $actor, null, null, [
                'old' => $old?->toDateString(), 'new' => $locked->run_off_next_settlement_on->toDateString(),
            ]);

            return $locked;
        });
    }

    /**
     * "Move carry-over to IA-…" (§8.4, admin): a renewal made during run-off takes the open items, their tied principal
     * and (through the chain) the loss balance; the run-off ends without a further settlement.
     *
     * @throws TransitionNotAllowed
     */
    public function moveCarryOver(InvestmentAgreement $agreement, User $actor): InvestmentAgreement
    {
        Gate::forUser($actor)->authorize('moveCarryOver', $agreement);

        return DB::transaction(function () use ($agreement, $actor): InvestmentAgreement {
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('moveCarryOver', $locked);
            $renewal = $locked->renewal()->whereIn('status', [InvestmentAgreementStatus::Draft, InvestmentAgreementStatus::Active])->first();

            if ($renewal === null) {
                throw new TransitionNotAllowed(__('investments.settlements.errors.no_renewal'));
            }

            if ($locked->settlements()->where('status', '!=', InvestmentSettlementStatus::Approved)->exists()) {
                throw new TransitionNotAllowed(__('investments.settlements.errors.open_settlement'));
            }

            $count = InvestmentCarryItem::query()->where('from_agreement_id', $locked->id)->whereNull('to_agreement_id')
                ->where('status', InvestmentCarryStatus::Open)->update(['to_agreement_id' => $renewal->id, 'updated_at' => now()]);

            $locked->forceFill(['status' => InvestmentAgreementStatus::Settled, 'run_off_next_settlement_on' => null, 'run_off_ended_at' => now(),
                'run_off_ended_by' => $actor->id, 'run_off_end_reason' => __('investments.settlements.moved_to', ['number' => $renewal->number])])->save();
            $this->history->record($locked, InvestmentAgreementStatus::RunOff, InvestmentAgreementStatus::Settled, $actor, null, null,
                ['renewal' => $renewal->number, 'items' => $count], DocumentHistoryEvent::CarryOverMoved);
            $this->accounts->deriveClosed($locked->fresh());

            return $locked;
        });
    }

    /**
     * "End run-off by agreement" (§8.4, admin, reason; optional signed document as an attachment): every open item is
     * taken over by the company at landed cost; the tied principal is released in full; no profit, no loss. Recorded as
     * an approved final run-off settlement so principal and payouts follow the usual path.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function endRunOffByAgreement(InvestmentAgreement $agreement, User $actor, string $reason): InvestmentSettlement
    {
        $reason = InvestmentAccounts::requiredText($reason, 'reason');
        Gate::forUser($actor)->authorize('endRunOff', $agreement);

        return DB::transaction(function () use ($agreement, $actor, $reason): InvestmentSettlement {
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('endRunOff', $locked);

            if ($locked->settlements()->where('status', '!=', InvestmentSettlementStatus::Approved)->exists()) {
                throw new TransitionNotAllowed(__('investments.settlements.errors.open_settlement'));
            }

            $items = SettlementEstimator::heldItems($locked, false);
            $tied = DocumentTotals::wholeSum($items->sum(fn (InvestmentCarryItem $item): float => (float) $item->cost_total * (float) $item->funded_fraction));
            $previous = $locked->settlements()->where('status', InvestmentSettlementStatus::Approved)->latest('approved_at')->first();
            $broughtForward = $this->lossBroughtForward($locked->chainRootId(), null);

            $settlement = $locked->settlements()->create([
                'chain_root_id' => $locked->chainRootId(), 'kind' => InvestmentSettlementKind::RunOff, 'status' => InvestmentSettlementStatus::Approved,
                'period_from' => $previous?->cut_off_on->copy()->addDay() ?? $locked->ends_on->copy()->addDay(), 'cut_off_on' => today(),
                'carry_in_value' => DocumentTotals::wholeSum((float) $items->sum('cost_total')), 'final_profit' => 0, 'investor_base' => 0,
                'loss_brought_forward' => $broughtForward, 'adjusted_base' => -$broughtForward, 'loss_carried_forward' => $broughtForward,
                'profit_share_pct' => $locked->profit_share_pct, 'principal_released' => $tied, 'principal_tied' => 0, 'finance_note' => $reason,
                'created_by' => $actor->id,
            ]);
            $settlement->forceFill(['approved_by' => $actor->id, 'approved_at' => now(), 'confirmed_by' => $actor->id, 'confirmed_at' => now(),
                'is_final' => true, 'computed_at' => now(), 'snapshot' => ['ended_by_agreement' => true, 'taken_over' => $items->pluck('id')->all()]])->save();

            foreach ($items as $item) {
                $item->forceFill(['status' => InvestmentCarryStatus::TakenOver, 'settled_in_id' => $settlement->id, 'taken_over_by' => $actor->id, 'taken_over_at' => now()])->save();
            }

            $this->history->record($settlement, null, InvestmentSettlementStatus::Approved, $actor, $reason, null, ['taken_over' => $items->count(), 'released' => $tied], DocumentHistoryEvent::RunOffEndedByAgreement);
            $locked->forceFill(['status' => InvestmentAgreementStatus::Settled, 'run_off_next_settlement_on' => null, 'run_off_ended_at' => now(),
                'run_off_ended_by' => $actor->id, 'run_off_end_reason' => $reason])->save();
            $this->history->record($locked, InvestmentAgreementStatus::RunOff, InvestmentAgreementStatus::Settled, $actor, $reason, null,
                ['taken_over' => $items->count(), 'released' => $tied], DocumentHistoryEvent::RunOffEndedByAgreement);
            $this->accounts->deriveClosed($locked->fresh());

            return $settlement;
        });
    }

    /**
     * Run the estimate and store it on a draft (lines rewritten, snapshot, totals).
     */
    private function compute(InvestmentSettlement $settlement): void
    {
        $plan = $this->estimator->estimate($settlement->fresh(['agreement']));
        $settlement->lines()->delete();

        foreach ($plan['sales'] as $sale) {
            $settlement->lines()->create(self::line(InvestmentSettlementLineKind::Sale, $sale));
        }

        foreach ($plan['writeoffs'] as $row) {
            $settlement->lines()->create(self::line(InvestmentSettlementLineKind::Writeoff, $row + ['revenue_net' => 0]));
        }

        foreach ($plan['recoveries'] as $row) {
            $settlement->lines()->create(self::line(InvestmentSettlementLineKind::Recovery, $row + ['cost_total' => 0, 'unit_cost' => 0]));
        }

        $settlement->forceFill(collect($plan)->only([
            'revenue_net', 'cost_of_sales', 'writeoff_cost', 'recovery_revenue', 'gross_margin', 'pool_landed_cost', 'contributions_total',
            'funded_fraction', 'carry_in_value', 'carry_out_value', 'pending_sales_value', 'principal_tied', 'principal_released', 'is_final',
        ])->all() + [
            'snapshot' => collect($plan)->only(['pool_fraction', 'principal_tied_in', 'pending', 'unsold', 'consumed_carry', 'held', 'writeoffs', 'recoveries', 'sales'])->all(),
            'computed_at' => now(),
        ])->save();
    }

    /**
     * §8.8: base = final × weighted fraction; adjusted = base − loss brought forward (chain, approval order); the share
     * when positive, else the loss carried forward.
     */
    private function applyLedger(InvestmentSettlement $settlement): void
    {
        $base = DocumentTotals::wholeSum((float) $settlement->final_profit * (float) $settlement->funded_fraction);
        $broughtForward = $this->lossBroughtForward($settlement->chain_root_id, $settlement->id);
        $adjusted = DocumentTotals::wholeSum($base - $broughtForward);

        $settlement->forceFill([
            'investor_base' => $base,
            'loss_brought_forward' => $broughtForward,
            'loss_used' => min($broughtForward, max(0.0, $base)),
            'adjusted_base' => $adjusted,
            'investor_share' => $adjusted > 0 ? DocumentTotals::wholeSum($adjusted * (float) $settlement->profit_share_pct / 100) : 0,
            'loss_carried_forward' => $adjusted < 0 ? -$adjusted : 0,
        ])->save();
    }

    private function lossBroughtForward(string $chainRootId, ?int $exceptId): float
    {
        $previous = InvestmentSettlement::query()->where('chain_root_id', $chainRootId)->where('status', InvestmentSettlementStatus::Approved)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->orderByDesc('approved_at')->orderByDesc('id')->first();

        return (float) ($previous?->loss_carried_forward ?? 0);
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function assertNoEarlierOpen(InvestmentSettlement $settlement): void
    {
        $earlier = InvestmentSettlement::query()->where('chain_root_id', $settlement->chain_root_id)->where('id', '<', $settlement->id)
            ->where('status', '!=', InvestmentSettlementStatus::Approved)->with('agreement:id,number')->first();

        if ($earlier !== null) {
            throw new TransitionNotAllowed(__('investments.settlements.errors.earlier_open', ['number' => $earlier->agreement?->number]));
        }
    }

    /**
     * Write the carry-over and return what was changed (for Reopen).
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<array<string, mixed>>
     */
    private function applyCarryOver(InvestmentSettlement $settlement, InvestmentAgreement $agreement, array $snapshot, ?InvestmentAgreement $renewal): array
    {
        $applied = [];
        $to = $renewal?->id;
        $update = function (InvestmentCarryItem $item, array $values) use (&$applied): void {
            $before = $item->only(array_keys($values));
            $item->forceFill($values)->save();
            $applied[] = ['op' => 'update', 'id' => $item->id, 'before' => self::plain($before), 'after' => self::plain($item->only(array_keys($values)))];
        };
        $create = function (array $values) use (&$applied, $settlement, $agreement, $to): InvestmentCarryItem {
            $item = InvestmentCarryItem::query()->create($values + [
                'status' => InvestmentCarryStatus::Open, 'chain_root_id' => $agreement->chainRootId(), 'from_agreement_id' => $agreement->id,
                'to_agreement_id' => $to, 'created_in_settlement_id' => $settlement->id,
            ]);
            $applied[] = ['op' => 'create', 'id' => $item->id];

            return $item;
        };

        $unsoldByCarry = collect($snapshot['unsold'] ?? [])->whereNotNull('carry_item_id')->keyBy('carry_item_id');
        $pendingByCarry = collect($snapshot['pending'] ?? [])->whereNotNull('carry_item_id')->keyBy('carry_item_id');
        $recognisedCarry = collect($snapshot['sales'] ?? [])->whereNotNull('carry_item_id')->pluck('carry_item_id')->unique();

        foreach (InvestmentCarryItem::query()->whereIn('id', (array) ($snapshot['held'] ?? []))->lockForUpdate()->get() as $item) {
            if ($item->kind === InvestmentCarryKind::Unsold) {
                $consumed = (float) (($snapshot['consumed_carry'] ?? [])[$item->id] ?? 0);
                $remainder = $unsoldByCarry->get($item->id);

                if ($consumed <= 0) {
                    $update($item, ['from_agreement_id' => $agreement->id, 'to_agreement_id' => $to]);

                    continue;
                }

                // The consumed part keeps the item's total minus what is carried on (exact whole sums, QA m1).
                $update($item, ['status' => InvestmentCarryStatus::Recognised, 'settled_in_id' => $settlement->id, 'qty' => $consumed,
                    'cost_total' => DocumentTotals::wholeSum((float) $item->cost_total - (float) ($remainder['cost_total'] ?? 0))]);

                if ($remainder !== null) {
                    $create(['kind' => InvestmentCarryKind::Unsold, 'product_id' => $item->product_id, 'goods_receipt_item_id' => $item->goods_receipt_item_id,
                        'received_at' => $item->received_at, 'qty' => $remainder['qty'], 'landed_unit_cost' => $item->landed_unit_cost,
                        'cost_total' => $remainder['cost_total'], 'funded_fraction' => $item->funded_fraction, 'note' => $item->note]);
                }
            } elseif ($recognisedCarry->contains($item->id)) {
                $update($item, ['status' => InvestmentCarryStatus::Recognised, 'settled_in_id' => $settlement->id]);
            } elseif ($pendingByCarry->has($item->id)) {
                $update($item, ['from_agreement_id' => $agreement->id, 'to_agreement_id' => $to]);
            }
        }

        foreach ($snapshot['unsold'] ?? [] as $row) {
            if ($row['carry_item_id'] === null) {
                $create(['kind' => InvestmentCarryKind::Unsold, 'product_id' => $row['product_id'], 'goods_receipt_item_id' => $row['goods_receipt_item_id'],
                    'received_at' => $row['received_at'] === null ? null : Carbon::parse($row['received_at']), 'qty' => $row['qty'],
                    'landed_unit_cost' => $row['unit_cost'], 'cost_total' => $row['cost_total'], 'funded_fraction' => $row['fraction']]);
            }
        }

        foreach ($snapshot['pending'] ?? [] as $row) {
            if ($row['carry_item_id'] === null) {
                $create(['kind' => InvestmentCarryKind::PendingSale, 'product_id' => $row['product_id'], 'goods_receipt_item_id' => $row['goods_receipt_item_id'],
                    'delivery_item_id' => $row['delivery_item_id'], 'order_item_id' => $row['order_item_id'], 'client_invoice_id' => $row['client_invoice_id'],
                    'received_at' => $row['received_at'] === null ? null : Carbon::parse($row['received_at']), 'qty' => $row['qty'],
                    'landed_unit_cost' => $row['unit_cost'], 'cost_total' => $row['cost_total'], 'revenue_net' => $row['revenue_net'], 'funded_fraction' => $row['fraction']]);
            }
        }

        foreach ($snapshot['writeoffs'] ?? [] as $row) {
            $writeoff = InvestmentCarryWriteoff::query()->find($row['writeoff_id']);
            $applied[] = ['op' => 'writeoff', 'id' => $writeoff->id];
            $writeoff->forceFill(['investment_settlement_id' => $settlement->id])->save();
            InvestmentCarryItem::query()->whereKey($writeoff->investment_carry_item_id)->update(['settled_in_id' => $settlement->id]);
        }

        foreach ($snapshot['recoveries'] ?? [] as $row) {
            $applied[] = ['op' => 'recovery', 'id' => $row['writeoff_id']];
            InvestmentCarryWriteoff::query()->whereKey($row['writeoff_id'])->update(['recovered_in_settlement_id' => $settlement->id, 'recovered_amount' => $row['revenue_net']]);
        }

        return $applied;
    }

    /**
     * @param  list<array<string, mixed>>  $applied
     */
    private function undoCarryOver(array $applied): void
    {
        foreach (array_reverse($applied) as $change) {
            match ($change['op']) {
                'create' => InvestmentCarryItem::query()->whereKey($change['id'])->delete(),
                'update' => InvestmentCarryItem::query()->whereKey($change['id'])->update($change['before'] + ['updated_at' => now()]),
                'writeoff' => tap(InvestmentCarryWriteoff::query()->find($change['id']), function (?InvestmentCarryWriteoff $writeoff): void {
                    $writeoff?->forceFill(['investment_settlement_id' => null])->save();
                    InvestmentCarryItem::query()->whereKey($writeoff?->investment_carry_item_id)->update(['settled_in_id' => null]);
                }),
                'recovery' => InvestmentCarryWriteoff::query()->whereKey($change['id'])->update(['recovered_in_settlement_id' => null, 'recovered_amount' => null]),
                'rollover' => $this->accounts->undoRollOver($change),
                default => null,
            };
        }
    }

    /**
     * The agreement after an approved settlement: period → settled (renewal or nothing carried) or run-off (+3 months
     * from ends_on); run-off → next date +3 months, or settled when nothing is left (final).
     */
    private function moveAgreementOn(InvestmentAgreement $agreement, InvestmentSettlement $settlement, bool $hasRenewal, User $actor): void
    {
        $leftInRunOff = InvestmentCarryItem::query()->where('from_agreement_id', $agreement->id)->whereNull('to_agreement_id')
            ->where('status', InvestmentCarryStatus::Open)->exists();
        $from = $agreement->status;

        if ($settlement->kind === InvestmentSettlementKind::Period) {
            $to = ! $hasRenewal && $leftInRunOff ? InvestmentAgreementStatus::RunOff : InvestmentAgreementStatus::Settled;
            $agreement->forceFill(['status' => $to, 'run_off_next_settlement_on' => $to === InvestmentAgreementStatus::RunOff ? $agreement->ends_on->copy()->addMonthsNoOverflow(3) : null])->save();
        } else {
            $to = $leftInRunOff ? InvestmentAgreementStatus::RunOff : InvestmentAgreementStatus::Settled;
            $next = ($agreement->run_off_next_settlement_on ?? $settlement->cut_off_on)->copy()->addMonthsNoOverflow(3);
            $agreement->forceFill(['status' => $to, 'run_off_next_settlement_on' => $to === InvestmentAgreementStatus::RunOff ? $next : null])->save();

            if (! $leftInRunOff) {
                $settlement->forceFill(['is_final' => true])->save();
            }
        }

        if ($from !== $to) {
            $this->history->record($agreement, $from, $to, $actor, null, null, ['settlement' => $settlement->id]);
        }
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function authorizeApprove(InvestmentSettlement $settlement, User $actor): void
    {
        $response = Gate::forUser($actor)->inspect('approve', $settlement);

        if ($response->denied() && Gate::forUser($actor)->allows('decide', $settlement)) {
            throw new TransitionNotAllowed(__('investments.settlements.errors.own_confirmation'));
        }

        $response->authorize();
    }

    private function lock(InvestmentSettlement $settlement): InvestmentSettlement
    {
        $locked = InvestmentSettlement::query()->whereKey($settlement->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('investments.errors.gone'));
        }

        return $locked;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function line(InvestmentSettlementLineKind $kind, array $row): array
    {
        return [
            'kind' => $kind, 'product_id' => $row['product_id'] ?? null, 'goods_receipt_item_id' => $row['goods_receipt_item_id'] ?? null,
            'investment_carry_item_id' => $row['carry_item_id'] ?? null, 'delivery_item_id' => $row['delivery_item_id'] ?? null,
            'order_item_id' => $row['order_item_id'] ?? null, 'client_invoice_id' => $row['client_invoice_id'] ?? null, 'qty' => $row['qty'] ?? 0,
            'landed_unit_cost' => $row['unit_cost'] ?? 0, 'cost_total' => $row['cost_total'] ?? 0, 'revenue_net' => $row['revenue_net'] ?? 0,
            'funded_fraction' => $row['fraction'] ?? 0, 'paid_on' => $row['paid_on'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function plain(array $values): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            default => $value,
        }, $values);
    }
}
