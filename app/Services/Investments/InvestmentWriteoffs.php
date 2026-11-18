<?php

namespace App\Services\Investments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\InvestmentCarryStatus;
use App\Enums\InvestmentWriteoffReason;
use App\Models\Attachment;
use App\Models\InvestmentAgreement;
use App\Models\InvestmentCarryItem;
use App\Models\InvestmentCarryWriteoff;
use App\Models\User;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Closing a carry item by hand (S12b review §8.9, spec §3.4, B4): finance proposes (reason; text for "other"), an
 * admin other than the proposer approves (sole admin logged) or rejects with a comment. Approval writes the item off
 * at once; the next settlement of its holder books cost × fraction against the investor's result (user 2026-11-18)
 * and releases its tied principal. The goods are company goods from then on.
 */
class InvestmentWriteoffs
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * @throws TransitionNotAllowed|ValidationException
     */
    public function propose(InvestmentCarryItem $item, User $actor, InvestmentWriteoffReason|string $reason, ?string $text = null): InvestmentCarryWriteoff
    {
        Gate::forUser($actor)->authorize('proposeWriteoff', $item);
        $reason = $reason instanceof InvestmentWriteoffReason ? $reason : InvestmentWriteoffReason::tryFrom($reason);
        $text = trim((string) $text);

        if ($reason === null || $reason === InvestmentWriteoffReason::AgreedTakeover) {
            throw ValidationException::withMessages(['reason' => __('investments.writeoffs.errors.reason')]);
        }

        if ($reason === InvestmentWriteoffReason::Other && $text === '') {
            throw ValidationException::withMessages(['reason_text' => __('investments.errors.reason_required')]);
        }

        if (mb_strlen($text) > 500) {
            throw ValidationException::withMessages(['reason_text' => __('investments.errors.too_long', ['max' => 500])]);
        }

        return DB::transaction(function () use ($item, $actor, $reason, $text): InvestmentCarryWriteoff {
            $locked = InvestmentCarryItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('proposeWriteoff', $locked);

            if (self::pending($locked) !== null) {
                throw new TransitionNotAllowed(__('investments.writeoffs.errors.already_proposed'));
            }

            $writeoff = $locked->writeoffs()->create([
                'reason' => $reason, 'reason_text' => $text === '' ? null : $text, 'proposed_by' => $actor->id, 'proposed_at' => now(),
            ]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::WriteoffProposed, $actor, $text === '' ? null : $text, null, ['reason' => $reason->value]);

            return $writeoff;
        });
    }

    /**
     * @throws TransitionNotAllowed
     */
    public function approve(InvestmentCarryWriteoff $writeoff, User $actor): InvestmentCarryWriteoff
    {
        $this->authorizeApprove($writeoff, $actor);

        return DB::transaction(function () use ($writeoff, $actor): InvestmentCarryWriteoff {
            $item = InvestmentCarryItem::query()->whereKey($writeoff->investment_carry_item_id)->lockForUpdate()->firstOrFail();
            $locked = InvestmentCarryWriteoff::query()->whereKey($writeoff->id)->lockForUpdate()->firstOrFail();
            $this->authorizeApprove($locked, $actor);

            if ($item->status !== InvestmentCarryStatus::Open) {
                throw new TransitionNotAllowed(__('investments.writeoffs.errors.not_open'));
            }

            $self = (int) $locked->proposed_by === $actor->id;
            $locked->forceFill(['approved_by' => $actor->id, 'approved_at' => now(), 'self_approved' => $self])->save();
            $item->forceFill(['status' => InvestmentCarryStatus::WrittenOff])->save();
            $this->history->record($item, InvestmentCarryStatus::Open, InvestmentCarryStatus::WrittenOff, $actor, null, null,
                array_filter(['reason' => $locked->reason->value, 'self_approved' => $self ?: null]), DocumentHistoryEvent::WriteoffApproved);

            // §8.4: the last open item of a run-off written off → the final settlement is due now.
            if ($item->to_agreement_id === null && ($holder = InvestmentAgreement::query()->find($item->from_agreement_id)) !== null) {
                app(RunOffDue::class)->check($holder);
            }

            return $locked;
        });
    }

    /**
     * @throws TransitionNotAllowed|ValidationException
     */
    public function reject(InvestmentCarryWriteoff $writeoff, User $actor, string $comment): InvestmentCarryWriteoff
    {
        $comment = InvestmentAccounts::requiredText($comment, 'comment');
        Gate::forUser($actor)->authorize('reject', $writeoff);

        return DB::transaction(function () use ($writeoff, $actor, $comment): InvestmentCarryWriteoff {
            $locked = InvestmentCarryWriteoff::query()->whereKey($writeoff->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('reject', $locked);
            $locked->forceFill(['rejected_by' => $actor->id, 'rejected_at' => now(), 'reject_comment' => $comment])->save();
            $item = $locked->carryItem;
            $this->history->event($item, $item->status, DocumentHistoryEvent::WriteoffRejected, $actor, $comment, null, ['reason' => $locked->reason->value]);

            return $locked;
        });
    }

    /**
     * The optional supporting document of a proposal (§8.9), while it waits; logged on the carry item.
     *
     * @throws TransitionNotAllowed
     */
    public function attachDocument(InvestmentCarryWriteoff $writeoff, User $actor, UploadedFile $file): Attachment
    {
        Gate::forUser($actor)->authorize('attachDocument', $writeoff);
        InvestmentFiles::validate($file);

        return DB::transaction(function () use ($writeoff, $actor, $file): Attachment {
            $locked = InvestmentCarryWriteoff::query()->whereKey($writeoff->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('attachDocument', $locked);

            return app(InvestmentFiles::class)->store($locked, $file, $actor, $locked->carryItem);
        });
    }

    public function removeDocument(InvestmentCarryWriteoff $writeoff, User $actor): void
    {
        DB::transaction(function () use ($writeoff, $actor): void {
            $locked = InvestmentCarryWriteoff::query()->whereKey($writeoff->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('attachDocument', $locked);
            app(InvestmentFiles::class)->remove($locked, $actor, $locked->carryItem);
        });
    }

    /**
     * The proposal waiting for the admin, if any.
     */
    public static function pending(InvestmentCarryItem $item): ?InvestmentCarryWriteoff
    {
        return $item->writeoffs()->whereNull('approved_at')->whereNull('rejected_at')->first();
    }

    /**
     * @throws TransitionNotAllowed
     */
    private function authorizeApprove(InvestmentCarryWriteoff $writeoff, User $actor): void
    {
        $response = Gate::forUser($actor)->inspect('approve', $writeoff);

        if ($response->denied() && Gate::forUser($actor)->allows('reject', $writeoff)) {
            throw new TransitionNotAllowed(__('investments.writeoffs.errors.own_proposal'));
        }

        $response->authorize();
    }
}
