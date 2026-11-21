<?php

namespace App\Services\Documents;

use App\Enums\DocumentHistoryEvent;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StatusChangeSource;
use App\Enums\SupplierInvoiceCheck;
use App\Enums\SupplierInvoiceLineType;
use App\Enums\SupplierInvoiceParseState;
use App\Enums\SupplierInvoiceRejectReason;
use App\Enums\SupplierInvoiceSource;
use App\Enums\SupplierInvoiceStatus;
use App\Jobs\ParseSupplierInvoice;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\GoodsReceiptExpense;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\User;
use App\Policies\PriceAgreementPolicy;
use App\Services\OneC\SupplierInvoiceSync;
use App\Services\Payments\SupplierInvoicePayments;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The only writer of supplier_invoices.status apart from payment allocation (S13 review §3 with the user decisions of
 * 2026-11-19/20):
 *
 *   — → new (bot intake from the intake group, actor null; or a CRM user with supplier-invoices.manage)
 *   new → needs_review (evaluate(): a check failed) · new / needs_review → approved (evaluate(): every check passed,
 *   auto_approved, approver null)
 *   new / needs_review → matched ("Confirm match", manage; blocking checks refuse, exceptions need a comment)
 *   matched → needs_review ("Send back", approve, comment)
 *   matched → approved ("Approve", approve: clean only, never by a preparer unless the sole admin; or "Approve anyway",
 *   override: exceptions or a prepayment, reason required, same SoD rule) — queued for 1C
 *   approved → matched ("Reopen", approve, reason; no allocations, not in 1C yet)
 *   new / needs_review / matched → rejected (manage or approve) · approved → rejected (approve, no allocations)
 *   approved ↔ partially_paid ↔ paid: SupplierInvoicePayments (1C outgoing payments).
 *
 * Every change runs in a transaction with locks PO → PO lines → invoice (the goods receipt order), re-checks the
 * status and the match inside the lock and writes status history. Nothing is ever deleted.
 */
class SupplierInvoiceWorkflow
{
    public function __construct(
        private StatusRecorder $history,
        private SupplierInvoiceMatcher $matcher,
        private SupplierInvoiceSync $oneC,
    ) {}

    /**
     * A new invoice. $actor null = bot intake (the intake group; whoever posted it, $telegram carries who). Files are
     * Telegram ids only (supplier_invoice_files).
     *
     * @param  array<string, mixed>  $header  see header()
     * @param  list<array<string, mixed>>  $lines  see lines()
     * @param  array{telegram_sender_id?: ?int, telegram_sender_name?: ?string, telegram_media_group_id?: ?string, submitted_by?: ?int, parse_state?: ?SupplierInvoiceParseState}  $intake
     * @param  list<array<string, mixed>>  $files  supplier_invoice_files columns (page_no defaults to the order)
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function create(?User $actor, array $header = [], array $lines = [], SupplierInvoiceSource $source = SupplierInvoiceSource::Manual, array $intake = [], array $files = []): SupplierInvoice
    {
        if ($actor !== null) {
            Gate::forUser($actor)->authorize('create', SupplierInvoice::class);
        }

        $values = $this->header($header, null);
        $lines = $this->lines($lines);

        return DB::transaction(function () use ($actor, $values, $lines, $source, $intake, $files): SupplierInvoice {
            $invoice = new SupplierInvoice([
                ...$values,
                'number' => DocumentSequence::next('supplier_invoice'),
                'status' => SupplierInvoiceStatus::New,
                'source' => $source,
                'created_by' => $actor?->id,
                // Keyed in by a person: every value is a person's, so it is never approved automatically.
                'edited_by' => $actor?->id,
                'edited_at' => $actor === null ? null : now(),
                'submitted_by' => $intake['submitted_by'] ?? $actor?->id,
                'telegram_sender_id' => $intake['telegram_sender_id'] ?? null,
                'telegram_sender_name' => isset($intake['telegram_sender_name']) ? mb_substr((string) $intake['telegram_sender_name'], 0, 255) : null,
                'telegram_media_group_id' => $intake['telegram_media_group_id'] ?? null,
                'parse_state' => $intake['parse_state'] ?? null,
            ]);
            $invoice->addPreparer($actor);
            $invoice->addPreparer(isset($intake['submitted_by']) ? User::query()->find($intake['submitted_by']) : null);
            $this->saveWithDuplicateGuard($invoice);

            foreach (array_values($files) as $index => $file) {
                $invoice->files()->create(['page_no' => $index + 1, ...collect($file)->only(['page_no', 'telegram_chat_id', 'telegram_message_id', 'telegram_file_id', 'telegram_file_unique_id', 'mime', 'size', 'original_name'])->all()]);
            }

            $this->writeLines($invoice, $lines);
            $this->history->record($invoice, null, SupplierInvoiceStatus::New, $actor, null, $actor === null ? StatusChangeSource::Telegram : null, array_filter([
                'source' => $source->value,
                'telegram_sender' => $intake['telegram_sender_name'] ?? null,
                'pages' => count($files) ?: null,
            ]));

            return $invoice->refresh();
        });
    }

    /**
     * Save the header and / or replace the lines of a new / needs-review invoice; the checks are run again and stored.
     *
     * @param  array<string, mixed>  $header
     * @param  list<array<string, mixed>>|null  $lines
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function update(SupplierInvoice $invoice, User $actor, array $header, ?array $lines = null): SupplierInvoice
    {
        $lines = $lines === null ? null : $this->lines($lines);

        return DB::transaction(function () use ($invoice, $actor, $header, $lines): SupplierInvoice {
            $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES, filled($header['company_id'] ?? null) ? (int) $header['company_id'] : null);
            Gate::forUser($actor)->authorize('update', $row);
            $values = $this->header($header, $row);
            $row->fill($values);
            $fields = array_keys($row->getDirty());
            $readChanged = array_intersect($fields, self::READ_FIELDS) !== [];

            if ($lines !== null) {
                $readChanged = $readChanged || self::readFingerprint($row->items()->get()->map(fn (SupplierInvoiceItem $item): array => $item->only(['line_type', 'name', 'qty', 'line_total', 'vat_rate', 'vat_amount_read']))->all()) !== self::readFingerprint($lines);
            }

            // User, 2026-11-20: a changed read value means the invoice is never approved automatically.
            if ($readChanged) {
                $row->forceFill(['edited_by' => $actor->id, 'edited_at' => now()]);
            }

            if ($fields !== [] || $lines !== null) {
                $row->addPreparer($actor);
            }

            $this->saveWithDuplicateGuard($row);

            if ($lines !== null) {
                SupplierInvoiceItem::query()->where('supplier_invoice_id', $row->id)->delete();
                $this->writeLines($row, $lines);
                $fields[] = 'lines';
            }

            $this->storeChecks($row);

            if ($fields !== []) {
                $this->history->event($row, $row->status, DocumentHistoryEvent::Edited, $actor, null, null, ['fields' => array_values(array_unique($fields))]);
            }

            return $row->refresh();
        });
    }

    /**
     * Every failed check, read-only (the screen's "why it wasn't approved automatically"). Empty = clean.
     *
     * @return list<array{code: string}&array<string, mixed>>
     */
    public function cleanChecks(SupplierInvoice $invoice): array
    {
        return $this->matcher->checks($invoice->fresh() ?? $invoice);
    }

    /**
     * After parsing (Part B) or on demand: suggest product / PO-line links for unlinked lines, run every check, store
     * them; clean → approved automatically (auto_approved, approver null, queued for 1C); anything failed → stays for
     * a person (new → needs_review). Returns the failed checks.
     *
     * @return list<array<string, mixed>>
     */
    public function evaluate(SupplierInvoice $invoice, ?string $purchaseOrderNumber = null): array
    {
        return DB::transaction(function () use ($invoice, $purchaseOrderNumber): array {
            try {
                // The supplier's POs and lines first, then the invoice; links and RNI are read under those locks.
                $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES);
            } catch (TransitionNotAllowed) {
                return [];
            }

            $this->matcher->suggestLinks($row, $purchaseOrderNumber);
            $this->refreshTotals($row);
            $checks = $this->storeChecks($row);

            if ($checks === []) {
                $from = $row->status;
                $row->forceFill([
                    'status' => SupplierInvoiceStatus::Approved,
                    'auto_approved' => true,
                    'approved_by' => null,
                    'approved_at' => now(),
                    'matched_at' => now(),
                    'has_exceptions' => false,
                ])->save();
                $this->history->record($row, $from, SupplierInvoiceStatus::Approved, null, null, StatusChangeSource::System, null, DocumentHistoryEvent::AutoApproved);
                $this->oneC->markApproved($row);
                $this->recheckPrepaidRow($row);
            } elseif (collect($checks)->every(fn (array $check): bool => SupplierInvoiceCheck::tryFrom($check['code'])?->waitsForFinance() ?? false)) {
                // Clean apart from a hand edit or a much cheaper price: no person needs to confirm it, finance approves.
                $from = $row->status;
                $row->forceFill(['status' => SupplierInvoiceStatus::Matched, 'matched_by' => null, 'matched_at' => now(), 'has_exceptions' => false, 'exceptions_comment' => null])->save();
                $this->history->record($row, $from, SupplierInvoiceStatus::Matched, null, null, StatusChangeSource::System, ['checks' => array_column($checks, 'code')]);
            } elseif ($row->status === SupplierInvoiceStatus::New) {
                $row->forceFill(['status' => SupplierInvoiceStatus::NeedsReview])->save();
                $this->history->record($row, SupplierInvoiceStatus::New, SupplierInvoiceStatus::NeedsReview, null, null, StatusChangeSource::System, ['checks' => array_column($checks, 'code')]);
            }

            return $checks;
        });
    }

    /**
     * Claim a queued invoice for reading (S13 part B): queued → parsing in one conditional update, so only one parse
     * job ever reads it. A reading left "parsing" for STALE_PARSING_MINUTES (a worker killed mid-way) may be taken
     * over. False = someone else has it, or it was confirmed / rejected meanwhile.
     */
    public function startParsing(SupplierInvoice $invoice): bool
    {
        return SupplierInvoice::query()->whereKey($invoice->getKey())
            ->whereIn('status', array_map(fn (SupplierInvoiceStatus $status): string => $status->value, SupplierInvoice::OPEN_STATUSES))
            ->where(fn ($query) => $query->where('parse_state', SupplierInvoiceParseState::Queued->value)
                ->orWhere(fn ($query) => $query->where('parse_state', SupplierInvoiceParseState::Parsing->value)->where('updated_at', '<', now()->subMinutes(self::STALE_PARSING_MINUTES))))
            ->update(['parse_state' => SupplierInvoiceParseState::Parsing->value, 'updated_at' => now()]) === 1;
    }

    /**
     * A reading that has said "parsing" this long is taken to be dead (the job's own timeout is 5 minutes).
     */
    public const STALE_PARSING_MINUTES = 10;

    public static function isReadingNow(SupplierInvoice $invoice): bool
    {
        return $invoice->parse_state === SupplierInvoiceParseState::Queued
            || ($invoice->parse_state === SupplierInvoiceParseState::Parsing && $invoice->updated_at?->gt(now()->subMinutes(self::STALE_PARSING_MINUTES)));
    }

    /**
     * A read that will be retried (network, rate limit, overload): parsing → queued.
     */
    public function requeueParsing(SupplierInvoice $invoice): void
    {
        SupplierInvoice::query()->whereKey($invoice->getKey())->where('parse_state', SupplierInvoiceParseState::Parsing->value)
            ->update(['parse_state' => SupplierInvoiceParseState::Queued->value, 'updated_at' => now()]);
    }

    /**
     * Write what the reader got from the file (S13 part B) into an open invoice it is parsing: header, lines, the
     * validated values (ocr_payload, never the request or response body) and our confidence. This is not a person's
     * edit (edited_by untouched). $notInvoice: the reader says it isn't an invoice (nothing else is written). Run
     * evaluate() afterwards. Null = it was confirmed / rejected / re-queued meanwhile (nothing written).
     *
     * @param  array<string, mixed>  $header  see header()
     * @param  list<array<string, mixed>>  $lines  see lines()
     * @param  array<string, mixed>  $payload
     *
     * @throws TransitionNotAllowed when a value doesn't pass the line / header validation
     */
    public function applyParsed(SupplierInvoice $invoice, array $header, array $lines, array $payload, float $confidence, bool $notInvoice = false): ?SupplierInvoice
    {
        $lines = $notInvoice ? [] : $this->lines($lines);
        $header = $notInvoice ? [] : $header;

        return DB::transaction(function () use ($invoice, $header, $lines, $payload, $confidence, $notInvoice): ?SupplierInvoice {
            try {
                $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES, filled($header['company_id'] ?? null) ? (int) $header['company_id'] : null);
            } catch (TransitionNotAllowed) {
                return null;
            }

            if ($row->parse_state !== SupplierInvoiceParseState::Parsing) {
                return null;
            }

            $row->fill($this->header($header, $row));
            $row->forceFill([
                'parse_state' => $notInvoice ? SupplierInvoiceParseState::NotInvoice : SupplierInvoiceParseState::Parsed,
                'parse_error' => null,
                'parsed_at' => now(),
                'ocr_payload' => $payload,
                'ocr_confidence' => round(max(0, min(100, $confidence)), 2),
            ]);
            $this->saveWithDuplicateGuard($row);

            SupplierInvoiceItem::query()->where('supplier_invoice_id', $row->id)->delete();
            $this->writeLines($row, $lines);
            $this->storeChecks($row);
            $this->history->event($row, $row->status, DocumentHistoryEvent::Parsed, null, null, StatusChangeSource::System, array_filter([
                'confidence' => round($confidence, 2),
                'lines' => count($lines) ?: null,
                'not_invoice' => $notInvoice ?: null,
            ], fn (mixed $value): bool => $value !== null));

            return $row->refresh();
        });
    }

    /**
     * The file couldn't be read (after the retries, or a reply that isn't valid): parse_state failed with a short
     * reason (no secret, no body). Run evaluate() afterwards; a person reads it, or an admin asks to read it again.
     */
    public function markParseFailed(SupplierInvoice $invoice, string $reason): ?SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $reason): ?SupplierInvoice {
            try {
                $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES);
            } catch (TransitionNotAllowed) {
                return null;
            }

            if (! in_array($row->parse_state, [SupplierInvoiceParseState::Queued, SupplierInvoiceParseState::Parsing], true)) {
                return null;
            }

            $row->forceFill(['parse_state' => SupplierInvoiceParseState::Failed, 'parse_error' => mb_substr($reason, 0, 500), 'parsed_at' => now()])->save();
            $this->storeChecks($row);

            return $row;
        });
    }

    /**
     * "Read again" (admin, supplier-invoices.override; $actor null = the artisan command): an open invoice from the
     * intake group is queued to be read from its file once more. Its read values are replaced by the new reading;
     * a hand edit still keeps it from automatic approval.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function requestReparse(SupplierInvoice $invoice, ?User $actor): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $actor): SupplierInvoice {
            $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES);

            if ($actor !== null) {
                Gate::forUser($actor)->authorize('reparse', $row);
            }

            if ($row->source !== SupplierInvoiceSource::TelegramOcr || ! $row->files()->exists()) {
                throw new TransitionNotAllowed(__('supplier_invoices.errors.no_file'));
            }

            if (self::isReadingNow($row)) {
                throw new TransitionNotAllowed(__('supplier_invoices.errors.already_reading'));
            }

            $row->forceFill(['parse_state' => SupplierInvoiceParseState::Queued, 'parse_error' => null])->save();
            // "Being read" now blocks every approval until the new reading is written (or fails).
            $this->storeChecks($row);
            $this->history->event($row, $row->status, DocumentHistoryEvent::ReparseRequested, $actor, null, $actor === null ? StatusChangeSource::System : null);
            // The result shows in the CRM; the group isn't told again.
            ParseSupplierInvoice::dispatch($row->id, null, false)->afterCommit();

            return $row;
        });
    }

    /**
     * U1: the purchase manager marks a new / needs-review invoice as a prepayment (reason required): it is matched
     * against the PO alone and approved only by an admin ("Approve anyway").
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function markPrepayment(SupplierInvoice $invoice, User $actor, string $reason): SupplierInvoice
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($invoice, $actor, $reason): SupplierInvoice {
            $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES);
            Gate::forUser($actor)->authorize('update', $row);
            $this->refuseWhileReading($row);

            $row->addPreparer($actor);
            $row->forceFill(['is_prepayment' => true, 'prepayment_reason' => $reason, 'prepayment_marked_by' => $actor->id, 'prepayment_marked_at' => now()])->save();
            $this->storeChecks($row);
            $this->history->event($row, $row->status, DocumentHistoryEvent::PrepaymentMarked, $actor, $reason);

            return $row;
        });
    }

    /**
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function unmarkPrepayment(SupplierInvoice $invoice, User $actor): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $actor): SupplierInvoice {
            $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES);
            Gate::forUser($actor)->authorize('update', $row);
            $this->refuseWhileReading($row);

            if (! $row->is_prepayment) {
                return $row;
            }

            $row->addPreparer($actor);
            $row->forceFill(['is_prepayment' => false, 'prepayment_reason' => null, 'prepayment_marked_by' => null, 'prepayment_marked_at' => null])->save();
            $this->storeChecks($row);
            $this->history->event($row, $row->status, DocumentHistoryEvent::PrepaymentUnmarked, $actor);

            return $row;
        });
    }

    /**
     * "Confirm match" (U9: a person always confirms what the parser read): new / needs_review → matched. Blocking
     * checks refuse; remaining exceptions go on to the approver only with $exceptionsComment.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function confirmMatch(SupplierInvoice $invoice, User $actor, ?string $exceptionsComment = null): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $actor, $exceptionsComment): SupplierInvoice {
            $row = $this->lockAll($invoice, SupplierInvoice::OPEN_STATUSES);
            Gate::forUser($actor)->authorize('confirm', $row);
            $checks = $this->storeChecks($row);
            $this->refuseBlocking($checks);
            $exceptions = SupplierInvoiceMatcher::exceptions($checks);
            $comment = filled($exceptionsComment) ? mb_substr(trim((string) $exceptionsComment), 0, 2000) : null;

            if ($exceptions !== [] && $comment === null) {
                throw TransitionNotAllowed::on('exceptions_comment', __('supplier_invoices.errors.exceptions_comment_required'));
            }

            $from = $row->status;
            $row->addPreparer($actor);
            $row->forceFill([
                'status' => SupplierInvoiceStatus::Matched,
                'matched_by' => $actor->id,
                'matched_at' => now(),
                'has_exceptions' => $exceptions !== [],
                'exceptions_comment' => $exceptions !== [] ? $comment : null,
            ])->save();
            $this->history->record($row, $from, SupplierInvoiceStatus::Matched, $actor, $exceptions !== [] ? $comment : null, null, array_filter([
                'exceptions' => array_column($exceptions, 'code') ?: null,
                'prepayment' => $row->is_prepayment ?: null,
            ]) ?: null);

            return $row;
        });
    }

    /**
     * "Send back" by the approver (comment required): matched → needs_review; the confirmation is cleared.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function sendBack(SupplierInvoice $invoice, User $actor, string $comment): SupplierInvoice
    {
        $comment = self::reason($comment);

        return DB::transaction(function () use ($invoice, $actor, $comment): SupplierInvoice {
            $row = $this->lockAll($invoice, [SupplierInvoiceStatus::Matched]);
            Gate::forUser($actor)->authorize('sendBack', $row);

            $row->forceFill(['status' => SupplierInvoiceStatus::NeedsReview, 'matched_by' => null, 'matched_at' => null, 'has_exceptions' => false, 'exceptions_comment' => null])->save();
            $this->history->record($row, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::NeedsReview, $actor, $comment, null, null, DocumentHistoryEvent::Returned);

            return $row;
        });
    }

    /**
     * "Approve for payment" (finance or admin): a clean matched invoice only — no exception, no prepayment, nothing
     * blocking (re-checked under the locks). Never by its creator / sender / matcher / prepayment marker unless the
     * sole admin (self_approved). Queued for 1C.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function approve(SupplierInvoice $invoice, User $actor): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $actor): SupplierInvoice {
            $row = $this->lockAll($invoice, [SupplierInvoiceStatus::Matched]);
            $this->authorizeDecision($row, $actor, 'approve');
            $checks = $this->storeChecks($row);
            $this->refuseBlocking($checks);

            if (SupplierInvoiceMatcher::exceptions($checks) !== [] || $row->is_prepayment) {
                throw new TransitionNotAllowed(__('supplier_invoices.errors.not_clean', ['checks' => implode('; ', SupplierInvoiceMatcher::messages([...SupplierInvoiceMatcher::exceptions($checks), ...($row->is_prepayment ? [['code' => 'prepayment']] : [])]))]));
            }

            $self = $row->isPreparedBy($actor);
            $this->markApproved($row, $actor, $self, null);
            $this->history->record($row, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, $actor, null, null,
                $self ? ['self_approved' => true] : null, $self ? DocumentHistoryEvent::SelfApproved : DocumentHistoryEvent::Approved);

            return $row;
        });
    }

    /**
     * "Approve anyway" (U3; admin only, supplier-invoices.override): a matched invoice with exceptions, or a prepayment
     * (U1, against the PO alone). Reason required; blocking checks still refuse; same SoD rule as approve().
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function approveAnyway(SupplierInvoice $invoice, User $actor, string $reason, bool $bankConfirmed = false): SupplierInvoice
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($invoice, $actor, $reason, $bankConfirmed): SupplierInvoice {
            $row = $this->lockAll($invoice, [SupplierInvoiceStatus::Matched]);
            $this->authorizeDecision($row, $actor, 'approveAnyway');
            $checks = $this->storeChecks($row);
            $this->refuseBlocking($checks);
            $exceptions = SupplierInvoiceMatcher::exceptions($checks);

            if ($exceptions === [] && ! $row->is_prepayment) {
                throw new TransitionNotAllowed(__('supplier_invoices.errors.nothing_to_override'));
            }

            // User E (2026-11-21): past a bank mismatch only with "I phoned the supplier and confirmed the account".
            $bankMismatch = in_array(SupplierInvoiceCheck::BankMismatch->value, array_column($exceptions, 'code'), true);

            if ($bankMismatch && ! $bankConfirmed) {
                throw TransitionNotAllowed::on('bank_confirmed', __('supplier_invoices.errors.bank_confirmation_required'));
            }

            if ($bankMismatch) {
                $row->forceFill(['bank_confirmed_by' => $actor->id, 'bank_confirmed_at' => now()]);
            }

            $self = $row->isPreparedBy($actor);
            $this->markApproved($row, $actor, $self, $reason);
            $this->history->record($row, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved, $actor, $reason, null, array_filter([
                'checks' => array_column($exceptions, 'code') ?: null,
                'prepayment' => $row->is_prepayment ?: null,
                'bank_confirmed' => $bankMismatch ?: null,
                'self_approved' => $self ?: null,
            ]) ?: null, DocumentHistoryEvent::ApprovedAnyway);
            $this->recheckPrepaidRow($row);

            return $row;
        });
    }

    /**
     * "Reopen" (reason): approved → matched, only with no allocations and before 1C has it (then: reject + cancel in
     * 1C by hand). A queued push is dropped.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reopen(SupplierInvoice $invoice, User $actor, string $reason): SupplierInvoice
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($invoice, $actor, $reason): SupplierInvoice {
            $row = $this->lockAll($invoice, [SupplierInvoiceStatus::Approved]);
            Gate::forUser($actor)->authorize('reopen', $row);

            if (($refusal = SupplierInvoicePayments::allocationRefusal($row)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            if (filled($row->external_1c_id)) {
                throw new TransitionNotAllowed(__('supplier_invoices.errors.reopen_in_1c'));
            }

            $row->fill(['status' => SupplierInvoiceStatus::Matched, 'approved_by' => null, 'approved_at' => null, 'auto_approved' => false, 'approved_anyway' => false, 'approve_anyway_reason' => null, 'self_approved' => false]);
            $this->oneC->forget($row);
            $row->save();
            $this->history->record($row, SupplierInvoiceStatus::Approved, SupplierInvoiceStatus::Matched, $actor, $reason, null, null, DocumentHistoryEvent::Reopened);

            return $row;
        });
    }

    /**
     * Reject with a reason ("other" needs a text). New / needs_review / matched: the purchase manager, finance or admin;
     * approved: finance / admin, with no allocations. Frees its RNI and its supplier number; never sent to 1C (a
     * queued push is dropped; one 1C has shows the manual-cancel reminder).
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reject(SupplierInvoice $invoice, User $actor, SupplierInvoiceRejectReason|string $code, ?string $text = null): SupplierInvoice
    {
        $code = $code instanceof SupplierInvoiceRejectReason ? $code : SupplierInvoiceRejectReason::tryFrom($code);
        $text = filled($text) ? mb_substr(trim((string) $text), 0, 1000) : null;

        if ($code === null) {
            throw TransitionNotAllowed::on('reject_reason_code', __('supplier_invoices.errors.reason_required'));
        }

        if ($code === SupplierInvoiceRejectReason::Other && $text === null) {
            throw TransitionNotAllowed::on('reject_reason_text', __('crm.confirm.reason_required'));
        }

        return DB::transaction(function () use ($invoice, $actor, $code, $text): SupplierInvoice {
            $row = $this->lockAll($invoice, [...SupplierInvoice::OPEN_STATUSES, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::Approved]);
            Gate::forUser($actor)->authorize('reject', $row);

            if ($row->status === SupplierInvoiceStatus::Approved && ($refusal = SupplierInvoicePayments::allocationRefusal($row)) !== null) {
                throw new TransitionNotAllowed($refusal);
            }

            $from = $row->status;
            $row->fill(['status' => SupplierInvoiceStatus::Rejected, 'rejected_by' => $actor->id, 'rejected_at' => now(), 'reject_reason_code' => $code, 'reject_reason_text' => $text]);
            $this->oneC->forget($row);
            $row->save();
            $this->history->record($row, $from, SupplierInvoiceStatus::Rejected, $actor, $text ?? $code->label(), null, array_filter([
                'reason' => $code->value,
                'cancel_in_1c' => filled($row->external_1c_id) ?: null,
            ]));

            return $row;
        });
    }

    /**
     * U1 re-match on receipt: called after a receipt on $purchaseOrder is posted or cancelled, or the PO is closed.
     * A committed prepaid invoice whose billed qty posted receipts now cover gets goods_received_at (goods_arrived);
     * once the PO is received / closed and it still isn't covered, the short lines are flagged (goods_mismatch). Runs
     * inside the caller's transaction (the PO is locked there).
     */
    public function recheckPrepaid(PurchaseOrder $purchaseOrder): void
    {
        SupplierInvoice::query()->committed()->where('is_prepayment', true)
            ->whereHas('items.purchaseOrderItem', fn ($query) => $query->where('purchase_order_id', $purchaseOrder->id))
            ->orderBy('id')->lockForUpdate()->get()
            ->each(fn (SupplierInvoice $invoice) => $this->recheckPrepaidRow($invoice));
    }

    /**
     * "Koʻrib chiqildi" (spec §3.4, admin, comment required): clears the post-receipt differences of a prepaid invoice
     * (goods_mismatch), logged with the lines it had. Nothing else changes; a later receipt / cancel re-checks it.
     *
     * @throws TransitionNotAllowed|AuthorizationException
     */
    public function reviewGoodsMismatch(SupplierInvoice $invoice, User $actor, string $comment): SupplierInvoice
    {
        $comment = self::reason($comment);

        return DB::transaction(function () use ($invoice, $actor, $comment): SupplierInvoice {
            $row = SupplierInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first()
                ?? throw new TransitionNotAllowed(__('supplier_invoices.errors.gone'));
            Gate::forUser($actor)->authorize('reviewDifferences', $row);

            $lines = $row->goods_mismatch;
            $row->forceFill(['goods_mismatch' => null])->save();
            $this->history->event($row, $row->status, DocumentHistoryEvent::Reviewed, $actor, $comment, null, ['lines' => $lines]);

            return $row;
        });
    }

    private function recheckPrepaidRow(SupplierInvoice $invoice): void
    {
        if (! $invoice->is_prepayment || ! $invoice->isCommitted()) {
            return;
        }

        $items = $invoice->items()->with('purchaseOrderItem.purchaseOrder')->where('line_type', SupplierInvoiceLineType::Goods->value)->whereNotNull('purchase_order_item_id')->get();
        $ids = $items->pluck('purchase_order_item_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $received = $this->matcher->receivedQuantities($ids);
        $invoiced = $this->matcher->invoicedQuantities($ids);
        $short = [];

        foreach ($items as $item) {
            $id = (int) $item->purchase_order_item_id;

            if (($invoiced[$id] ?? 0) > ($received[$id] ?? 0)) {
                $short[] = ['line' => (int) $item->line_no, 'invoiced' => Quantity::fromMilli($invoiced[$id] ?? 0), 'received' => Quantity::fromMilli($received[$id] ?? 0)];
            }
        }

        if ($short === []) {
            if ($invoice->goods_received_at === null) {
                $invoice->forceFill(['goods_received_at' => now(), 'goods_mismatch' => null])->save();
                $this->history->event($invoice, $invoice->status, DocumentHistoryEvent::GoodsArrived, null, null, StatusChangeSource::System);
            }

            return;
        }

        $closed = $items->every(fn (SupplierInvoiceItem $item): bool => in_array($item->purchaseOrderItem?->purchaseOrder?->status, [PurchaseOrderStatus::Received, PurchaseOrderStatus::Closed], true));
        $changed = $invoice->goods_received_at !== null || ($closed && $invoice->goods_mismatch !== $short);

        if (! $changed) {
            return;
        }

        $invoice->forceFill(['goods_received_at' => null, 'goods_mismatch' => $closed ? $short : null])->save();

        if ($closed) {
            $this->history->event($invoice, $invoice->status, DocumentHistoryEvent::GoodsMismatch, null, null, StatusChangeSource::System, ['lines' => $short]);
        }
    }

    /**
     * Header columns read from the document: changing one by hand is an edit (no automatic approval).
     */
    private const READ_FIELDS = [
        'company_id', 'supplier_number', 'supplier_date', 'supplier_name_read', 'supplier_tax_id', 'supplier_bank_account',
        'supplier_bank_mfo', 'declared_total', 'currency', 'exchange_rate',
    ];

    /**
     * The read values of a set of lines (text, qty, amounts, VAT), product / PO links left out: linking is not an edit.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function readFingerprint(array $lines): string
    {
        return md5(json_encode(array_map(fn (array $line): array => [
            $line['line_type'] instanceof SupplierInvoiceLineType ? $line['line_type']->value : (string) ($line['line_type'] ?? 'goods'),
            trim((string) ($line['name'] ?? '')),
            Quantity::milli($line['qty'] ?? 0),
            DocumentTotals::wholeSum((float) ($line['line_total'] ?? 0)),
            round((float) ($line['vat_rate'] ?? 0), 2),
            ($line['vat_amount_read'] ?? null) === null ? null : DocumentTotals::wholeSum((float) $line['vat_amount_read']),
        ], array_values($lines))));
    }

    /**
     * Whether $user would self-approve (a preparer who is the sole admin).
     */
    public static function isSelfApproval(SupplierInvoice $invoice, User $user): bool
    {
        return $invoice->isPreparedBy($user) && PriceAgreementPolicy::isSoleAdmin($user);
    }

    /**
     * Spec addendum §9.6: while the file is queued / being read nothing but Reject changes the invoice.
     */
    private function refuseWhileReading(SupplierInvoice $row): void
    {
        if (self::isReadingNow($row)) {
            throw new TransitionNotAllowed(__('supplier_invoices.checks.being_read'));
        }
    }

    private function authorizeDecision(SupplierInvoice $row, User $actor, string $ability): void
    {
        $response = Gate::forUser($actor)->inspect($ability, $row);

        if ($response->denied() && Gate::forUser($actor)->allows('decide', $row) && $row->isPreparedBy($actor)) {
            throw new TransitionNotAllowed(__('supplier_invoices.errors.own_invoice'));
        }

        $response->authorize();
    }

    private function markApproved(SupplierInvoice $row, User $actor, bool $self, ?string $anywayReason): void
    {
        $row->forceFill([
            'status' => SupplierInvoiceStatus::Approved,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'auto_approved' => false,
            'approved_anyway' => $anywayReason !== null,
            'approve_anyway_reason' => $anywayReason,
            'self_approved' => $self,
        ])->save();
        $this->oneC->markApproved($row);
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     */
    private function refuseBlocking(array $checks): void
    {
        $blocking = SupplierInvoiceMatcher::blocking($checks);

        if ($blocking !== []) {
            throw new TransitionNotAllowed(__('supplier_invoices.errors.blocked', ['checks' => implode('; ', SupplierInvoiceMatcher::messages($blocking))]));
        }
    }

    /**
     * Run the checks, store the line states and the invoice's review reasons.
     *
     * @return list<array<string, mixed>>
     */
    private function storeChecks(SupplierInvoice $row): array
    {
        $row->unsetRelation('items');
        $row->unsetRelation('company');
        $checks = $this->matcher->checks($row, true);
        $row->forceFill(['review_reasons' => $checks ?: null])->save();
        $row->unsetRelation('items');

        return $checks;
    }

    /**
     * Lock the supplier's billable POs and their lines, then the invoice, and
     * check its status. The goods receipt order: PO → PO lines → document.
     *
     * @param  list<SupplierInvoiceStatus>  $expected
     */
    private function lockAll(SupplierInvoice $invoice, array $expected, ?int $newCompanyId = null): SupplierInvoice
    {
        // Nothing is read with a plain (snapshot) SELECT before the locks: on MySQL REPEATABLE READ the first plain
        // read fixes the transaction's read view, so every read up to the last lock is a locking read and the
        // links, quantities and RNI read afterwards see every commit made before the locks were taken. The supplier
        // comes from the caller's model; a different one found on the locked row is locked as well.
        $companyIds = array_values(array_unique(array_filter([$invoice->company_id === null ? null : (int) $invoice->company_id, $newCompanyId])));
        $this->lockPurchaseOrders($companyIds);

        $row = SupplierInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->first();

        if ($row === null) {
            throw new TransitionNotAllowed(__('supplier_invoices.errors.gone'));
        }

        // The supplier changed since the caller loaded it (a concurrent save): lock its POs as well.
        if ($row->company_id !== null && ! in_array((int) $row->company_id, $companyIds, true)) {
            $this->lockPurchaseOrders([(int) $row->company_id]);
        }

        // No other PO is locked: a line linked to another supplier's PO or to one that isn't billable is a blocking
        // check (wrong_supplier_po / po_not_open), so nothing can be approved on its quantities anyway.

        if (! in_array($row->status, $expected, true)) {
            throw new TransitionNotAllowed(__('crm.documents.errors.wrong_status', ['status' => $row->status->label()]));
        }

        return $row;
    }

    /**
     * Lock (id order) every billable PO of the suppliers, then all their lines: every PO line the matcher may read or
     * link is locked before the invoice (the goods receipt lock order: PO → PO lines → document).
     *
     * @param  list<int>  $companyIds
     * @return list<string> the locked PO ids
     */
    private function lockPurchaseOrders(array $companyIds): array
    {
        if ($companyIds === []) {
            return [];
        }

        // One locking read finds and locks the POs (id order), then their lines: no snapshot read before the locks.
        $poIds = PurchaseOrder::query()->whereIn('company_id', $companyIds)
            ->whereIn('status', array_map(fn ($status) => $status->value, SupplierInvoiceMatcher::BILLABLE_PO_STATUSES))
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();

        if ($poIds !== []) {
            PurchaseOrderItem::query()->whereIn('purchase_order_id', $poIds)->orderBy('id')->lockForUpdate()->get();
        }

        return $poIds;
    }

    /**
     * Sets duplicate_of_id when another non-rejected invoice of the supplier has the number in the same year (it may
     * then only be rejected), and saves; the DB unique index is the last guard against a race.
     */
    private function saveWithDuplicateGuard(SupplierInvoice $invoice): void
    {
        $invoice->duplicate_of_id = null;
        $invoice->duplicate_of_id = $this->matcher->duplicateOf($invoice)?->id;

        try {
            DB::transaction(fn () => $invoice->save());
        } catch (UniqueConstraintViolationException $exception) {
            $original = $this->matcher->duplicateOf($invoice);

            if ($original === null) {
                throw $exception;
            }

            $invoice->duplicate_of_id = $original->id;
            $invoice->save();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines  validated by lines()
     */
    private function writeLines(SupplierInvoice $invoice, array $lines): void
    {
        foreach (array_values($lines) as $index => $line) {
            $invoice->items()->create(['line_no' => $index + 1, ...$line]);
        }

        $this->refreshTotals($invoice);
    }

    private function refreshTotals(SupplierInvoice $invoice): void
    {
        $items = $invoice->items()->with('purchaseOrderItem')->get();
        $invoice->forceFill([...DocumentTotals::header($items), 'purchase_order_id' => SupplierInvoiceMatcher::headerPurchaseOrderId($items)])->save();
        $invoice->unsetRelation('items');
    }

    /**
     * Header input → columns. Unknown keys are ignored; the company must be a supplier (not investor-only).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function header(array $input, ?SupplierInvoice $current): array
    {
        $values = [];

        if (array_key_exists('company_id', $input)) {
            $companyId = filled($input['company_id']) ? (int) $input['company_id'] : null;

            if ($companyId !== null && ! Company::query()->whereKey($companyId)->where('is_supplier', true)->exists()) {
                throw TransitionNotAllowed::on('company_id', __('supplier_invoices.errors.not_a_supplier'));
            }

            $values['company_id'] = $companyId;
            $values['manager_id'] = $companyId === null ? null : Company::query()->whereKey($companyId)->value('manager_id');
        }

        foreach (['supplier_number' => 64, 'supplier_name_read' => 255, 'notes' => 2000] as $field => $max) {
            if (array_key_exists($field, $input)) {
                $values[$field] = filled($input[$field]) ? mb_substr(trim((string) $input[$field]), 0, $max) : null;
            }
        }

        foreach (['supplier_tax_id' => 14, 'supplier_bank_account' => 34, 'supplier_bank_mfo' => 11] as $field => $max) {
            if (array_key_exists($field, $input)) {
                $digits = preg_replace('/[^0-9A-Za-z]/', '', (string) $input[$field]);
                $values[$field] = $digits === '' ? null : mb_substr(strtoupper($digits), 0, $max);
            }
        }

        foreach (['supplier_date', 'due_date', 'exchange_rate_date'] as $field) {
            if (array_key_exists($field, $input)) {
                $values[$field] = self::date($input[$field], $field);
            }
        }

        if (array_key_exists('declared_total', $input)) {
            $values['declared_total'] = self::amount($input['declared_total'], 'declared_total', nullable: true);
        }

        if (array_key_exists('currency', $input)) {
            $currency = strtoupper(trim((string) $input['currency'])) ?: 'UZS';

            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                throw TransitionNotAllowed::on('currency', __('supplier_invoices.errors.currency'));
            }

            $values['currency'] = $currency;
        }

        $currency = $values['currency'] ?? $current?->currency ?? 'UZS';

        if ($currency === 'UZS') {
            $values['exchange_rate'] = null;
            $values['exchange_rate_date'] = null;
        } elseif (array_key_exists('exchange_rate', $input)) {
            $values['exchange_rate'] = is_numeric($input['exchange_rate']) && (float) $input['exchange_rate'] > 0 ? (float) $input['exchange_rate'] : null;
        }

        return $values;
    }

    /**
     * Line input → columns: line_type (goods), product_id, purchase_order_item_id (goods), goods_receipt_expense_id
     * (expense), name / sku / unit (snapshots, prefilled from the product or PO line), raw_description, qty (> 0, whole
     * for piece units), line_total (the document's VAT-inclusive whole sum), vat_rate (0–100), vat_amount (as on the
     * document, optional).
     *
     * @param  list<array<string, mixed>>  $input
     * @return list<array<string, mixed>>
     */
    private function lines(array $input): array
    {
        $lines = [];

        foreach (array_values($input) as $index => $line) {
            $no = $index + 1;
            $type = SupplierInvoiceLineType::tryFrom((string) ($line['line_type'] ?? 'goods')) ?? throw TransitionNotAllowed::on("line:{$no}:line_type", __('supplier_invoices.errors.line_type', ['line' => $no]));
            $poItem = filled($line['purchase_order_item_id'] ?? null) && $type === SupplierInvoiceLineType::Goods ? PurchaseOrderItem::query()->find((int) $line['purchase_order_item_id']) : null;
            $expense = filled($line['goods_receipt_expense_id'] ?? null) && $type === SupplierInvoiceLineType::Expense ? GoodsReceiptExpense::query()->find((int) $line['goods_receipt_expense_id']) : null;

            if (filled($line['purchase_order_item_id'] ?? null) && $type === SupplierInvoiceLineType::Goods && $poItem === null) {
                throw TransitionNotAllowed::on("line:{$no}:purchase_order_item_id", __('supplier_invoices.errors.po_line_gone', ['line' => $no]));
            }

            if (filled($line['goods_receipt_expense_id'] ?? null) && $type === SupplierInvoiceLineType::Expense && $expense === null) {
                throw TransitionNotAllowed::on("line:{$no}:goods_receipt_expense_id", __('supplier_invoices.errors.expense_gone', ['line' => $no]));
            }

            $productId = $type === SupplierInvoiceLineType::Goods ? (filled($line['product_id'] ?? null) ? (int) $line['product_id'] : $poItem?->product_id) : null;
            $product = $productId === null ? null : Product::withTrashed()->find($productId);

            if ($productId !== null && $product === null) {
                throw TransitionNotAllowed::on("line:{$no}:product_id", __('supplier_invoices.errors.product_gone', ['line' => $no]));
            }

            $unit = filled($line['unit'] ?? null) ? mb_substr(trim((string) $line['unit']), 0, 16) : ($poItem?->unit ?? $product?->unit ?? 'pcs');
            $qty = $line['qty'] ?? null;

            if (! is_numeric($qty) || (float) $qty <= 0 || ! Quantity::fitsUnit($qty, $unit)) {
                throw TransitionNotAllowed::on("line:{$no}:qty", __('supplier_invoices.errors.qty', ['line' => $no]));
            }

            $total = self::amount($line['line_total'] ?? null, "line:{$no}:line_total");
            $rate = $line['vat_rate'] ?? ($poItem?->vat_rate ?? $product?->vat_rate ?? 12);

            if (! is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100) {
                throw TransitionNotAllowed::on("line:{$no}:vat_rate", __('supplier_invoices.errors.vat_rate', ['line' => $no]));
            }

            $read = array_key_exists('vat_amount', $line) && $line['vat_amount'] !== null && $line['vat_amount'] !== '' ? self::amount($line['vat_amount'], "line:{$no}:vat_amount") : null;
            $computed = SupplierInvoiceMatcher::vatOf($total, (float) $rate);
            $name = trim((string) ($line['name'] ?? '')) ?: ($poItem?->name ?? $product?->name ?? trim((string) ($line['raw_description'] ?? '')));

            if ($name === '') {
                throw TransitionNotAllowed::on("line:{$no}:name", __('supplier_invoices.errors.name', ['line' => $no]));
            }

            $lines[] = [
                'line_type' => $type,
                'product_id' => $productId,
                'sku' => filled($line['sku'] ?? null) ? mb_substr(trim((string) $line['sku']), 0, 64) : ($poItem?->sku ?? $product?->sku),
                'name' => mb_substr($name, 0, 255),
                'unit' => $unit,
                'qty' => (float) $qty,
                'unit_price' => round($total / (float) $qty, 2),
                'discount_pct' => 0,
                'vat_rate' => (float) $rate,
                'line_total' => $total,
                'vat_amount' => $read !== null && abs($read - $computed) <= 1 ? $read : $computed,
                'vat_amount_read' => $read,
                'raw_description' => filled($line['raw_description'] ?? null) ? mb_substr((string) $line['raw_description'], 0, 2000) : null,
                'purchase_order_item_id' => $poItem?->id,
                'goods_receipt_expense_id' => $expense?->id,
            ];
        }

        return $lines;
    }

    /**
     * Whole UZS: digits with optional spaces; decimals .00 allowed (OCR); minus / letters refused.
     */
    private static function amount(mixed $value, string $field, bool $nullable = false): ?float
    {
        $text = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', (string) $value);

        if ($text === '' && $nullable) {
            return null;
        }

        if (! preg_match('/^\d+([.,]0{1,2})?$/', (string) $text)) {
            throw TransitionNotAllowed::on($field, __('supplier_invoices.errors.amount'));
        }

        return (float) (int) preg_replace('/[.,]0{1,2}$/', '', (string) $text);
    }

    private static function date(mixed $value, string $field): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                return Carbon::createFromFormat('Y-m-d', (string) $value)->startOfDay();
            }

            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', (string) $value)) {
                return Carbon::createFromFormat('d.m.Y', (string) $value)->startOfDay();
            }
        } catch (Throwable) {
            // Falls through to the error below.
        }

        throw TransitionNotAllowed::on($field, __('supplier_invoices.errors.date'));
    }

    private static function reason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw TransitionNotAllowed::on('reason', __('crm.confirm.reason_required'));
        }

        return mb_substr($reason, 0, 1000);
    }
}
