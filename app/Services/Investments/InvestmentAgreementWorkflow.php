<?php

namespace App\Services\Investments;

use App\Enums\AttachmentKind;
use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\GoodsReceiptStatus;
use App\Enums\InvestmentAgreementStatus;
use App\Enums\InvestmentPrincipalTerms;
use App\Enums\StatusChangeSource;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\DocumentSequence;
use App\Models\GoodsReceipt;
use App\Models\InvestmentAgreement;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Policies\InvestmentAgreementPolicy;
use App\Services\Documents\StatusRecorder;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Investment agreement lifecycle, Part A (S12b review §2.1 rows draft → active → ended, cancel; G5, G7, G8):
 *  - create a numbered draft for an approved, active investor (not archived, not blocked: G4);
 *  - edit the draft; Submit for activation (a flag) needs both dates, the share %, the signed date and the paper number;
 *  - the admin returns it (comment) or the creator / submitter withdraws it;
 *  - Activate (admin, never the creator or submitter unless the sole admin: self_activated);
 *  - Amend end date and End early (admin, reason); the daily job ends agreements whose ends_on has passed;
 *  - Cancel (admin, reason) while draft / active, refused once a contribution, carry-in or tagged receipt exists;
 *  - Renew = a new draft from the day after ends_on, linked by renewed_from_id / chain_root_id;
 *  - Delete only a draft that was never submitted; the optional scan of the signed paper on the private disk.
 * Every step goes to the agreement's document_status_history. Settlement, run-off and closing are Part B.
 */
class InvestmentAgreementWorkflow
{
    public function __construct(private StatusRecorder $history) {}

    /**
     * A new numbered draft for $investor. $data may preset the editable fields (see update()).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function create(Company $investor, User $actor, array $data = []): InvestmentAgreement
    {
        Gate::forUser($actor)->authorize('create', InvestmentAgreement::class);

        return DB::transaction(function () use ($investor, $actor, $data): InvestmentAgreement {
            $company = $this->lockInvestor($investor->id);
            $fields = $this->validFields($company, $data);

            $agreement = InvestmentAgreement::create([
                'number' => DocumentSequence::next('investment_agreement'),
                'status' => InvestmentAgreementStatus::Draft,
                'company_id' => $company->id,
                'created_by' => $actor->id,
                'currency' => 'UZS',
                'profit_basis' => 'after_tax',
            ] + $fields + self::defaults());

            $this->history->record($agreement, null, InvestmentAgreementStatus::Draft, $actor);

            return $agreement;
        });
    }

    /**
     * Save a draft that is not waiting. Keys: language, contact_user_id, committed_amount, profit_share_pct,
     * starts_on, ends_on, principal_terms, paper_number, signed_on, investor_note, internal_note. Absent keys keep
     * their value.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException|TransitionNotAllowed
     */
    public function update(InvestmentAgreement $agreement, User $actor, array $data): InvestmentAgreement
    {
        return DB::transaction(function () use ($agreement, $actor, $data): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('update', $locked);

            $locked->fill($this->validFields($locked->company, $data, $locked))->save();

            return $locked;
        });
    }

    /**
     * "Submit for activation" (a flag): both dates, the share %, the signed date and the paper number (G8).
     *
     * @throws ValidationException|TransitionNotAllowed
     */
    public function submit(InvestmentAgreement $agreement, User $actor): InvestmentAgreement
    {
        return DB::transaction(function () use ($agreement, $actor): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('update', $locked);
            self::assertComplete($locked);

            $locked->forceFill(['submitted_at' => now(), 'submitted_by' => $actor->id])->save();
            $this->history->event($locked, InvestmentAgreementStatus::Draft, DocumentHistoryEvent::Submitted, $actor);

            return $locked;
        });
    }

    /**
     * The creator or submitter takes a waiting draft back to edit it.
     */
    public function withdraw(InvestmentAgreement $agreement, User $actor): InvestmentAgreement
    {
        return DB::transaction(function () use ($agreement, $actor): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('withdraw', $locked);

            $locked->forceFill(['submitted_at' => null, 'submitted_by' => null])->save();
            $this->history->event($locked, InvestmentAgreementStatus::Draft, DocumentHistoryEvent::Withdrawn, $actor);

            return $locked;
        });
    }

    /**
     * The admin sends a waiting draft back with a comment.
     *
     * @throws ValidationException
     */
    public function returnToDraft(InvestmentAgreement $agreement, User $actor, string $comment): InvestmentAgreement
    {
        $comment = self::requiredText($comment, 'comment');

        return DB::transaction(function () use ($agreement, $actor, $comment): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('returnToDraft', $locked);

            $locked->forceFill(['submitted_at' => null, 'submitted_by' => null])->save();
            $this->history->event($locked, InvestmentAgreementStatus::Draft, DocumentHistoryEvent::Returned, $actor, $comment);

            return $locked;
        });
    }

    /**
     * Activate a waiting draft (admin). Its own creator / submitter only as the sole admin (self_activated). The
     * investor must still be an approved, active, unarchived investor and the period must not have ended.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function activate(InvestmentAgreement $agreement, User $actor): InvestmentAgreement
    {
        $this->authorizeActivate($agreement, $actor);

        return DB::transaction(function () use ($agreement, $actor): InvestmentAgreement {
            $this->lockInvestor($agreement->company_id);
            $locked = $this->lock($agreement);
            $this->authorizeActivate($locked, $actor);
            self::assertComplete($locked);

            if ($locked->ends_on->lt(today())) {
                throw new TransitionNotAllowed(__('investments.errors.period_over'));
            }

            $self = InvestmentAgreementPolicy::isOwnedBy($actor, $locked);
            $locked->forceFill([
                'status' => InvestmentAgreementStatus::Active,
                'activated_by' => $actor->id,
                'activated_at' => now(),
                'self_activated' => $self,
            ])->save();

            $this->history->record($locked, InvestmentAgreementStatus::Draft, InvestmentAgreementStatus::Active, $actor, null, null,
                $self ? ['self_activated' => true] : null, $self ? DocumentHistoryEvent::SelfActivated : null);

            return $locked;
        });
    }

    /**
     * The own-agreement rule gets its own message; anything else is the policy's 403 / 404.
     *
     * @throws TransitionNotAllowed
     */
    private function authorizeActivate(InvestmentAgreement $agreement, User $actor): void
    {
        $response = Gate::forUser($actor)->inspect('activate', $agreement);

        if ($response->denied() && Gate::forUser($actor)->allows('decide', $agreement)) {
            throw new TransitionNotAllowed(__('investments.errors.own_agreement'));
        }

        $response->authorize();
    }

    /**
     * Move the end date of an active agreement (admin, reason) before it has ended. Not before the start or today,
     * and not into the period of its renewal.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function amendEndDate(InvestmentAgreement $agreement, User $actor, ?string $endsOn, string $reason): InvestmentAgreement
    {
        $reason = self::requiredText($reason, 'reason');
        $date = self::date($endsOn, 'ends_on');

        return DB::transaction(function () use ($agreement, $actor, $date, $reason): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('amendEndDate', $locked);

            if ($locked->ends_on->lt(today())) {
                throw new TransitionNotAllowed(__('investments.errors.period_over'));
            }

            if ($date->lt(today()) || $date->lt($locked->starts_on)) {
                throw ValidationException::withMessages(['ends_on' => __('investments.errors.ends_on_too_early')]);
            }

            $renewal = $locked->renewal()->where('status', '!=', InvestmentAgreementStatus::Cancelled)->first();

            if ($renewal !== null && $renewal->starts_on !== null && $date->gte($renewal->starts_on)) {
                throw ValidationException::withMessages(['ends_on' => __('investments.errors.ends_on_overlaps_renewal', ['number' => $renewal->number])]);
            }

            $old = $locked->ends_on->toDateString();

            if ($old === $date->toDateString()) {
                return $locked;
            }

            $locked->forceFill(['ends_on' => $date])->save();
            $this->history->event($locked, InvestmentAgreementStatus::Active, DocumentHistoryEvent::EndDateChanged, $actor, $reason, null, [
                'old' => $old, 'new' => $date->toDateString(),
            ]);

            return $locked;
        });
    }

    /**
     * End early (G7, admin, reason): ended today; the period is cut to today and its pool is frozen. Settled by the
     * normal settlement (Part B).
     *
     * @throws ValidationException
     */
    public function endEarly(InvestmentAgreement $agreement, User $actor, string $reason): InvestmentAgreement
    {
        $reason = self::requiredText($reason, 'reason');

        return DB::transaction(function () use ($agreement, $actor, $reason): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('endEarly', $locked);

            $old = $locked->ends_on->toDateString();
            $locked->forceFill([
                'status' => InvestmentAgreementStatus::Ended,
                'ends_on' => $locked->ends_on->gt(today()) ? today() : $locked->ends_on,
                'ended_at' => now(),
                'ended_by' => $actor->id,
                'end_reason' => $reason,
            ])->save();
            $this->history->record($locked, InvestmentAgreementStatus::Active, InvestmentAgreementStatus::Ended, $actor, $reason, null,
                ['old_ends_on' => $old, 'ends_on' => $locked->ends_on->toDateString()], DocumentHistoryEvent::EndedEarly);

            return $locked;
        });
    }

    /**
     * The daily job: an active agreement whose ends_on has passed is ended by the system. True when it ended now.
     */
    public function endIfDue(InvestmentAgreement $agreement): bool
    {
        return DB::transaction(function () use ($agreement): bool {
            $locked = InvestmentAgreement::query()->whereKey($agreement->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isActive() || $locked->ends_on === null || ! $locked->ends_on->lt(today())) {
                return false;
            }

            $locked->forceFill(['status' => InvestmentAgreementStatus::Ended, 'ended_at' => now(), 'ended_by' => null])->save();
            $this->history->record($locked, InvestmentAgreementStatus::Active, InvestmentAgreementStatus::Ended, null, null, StatusChangeSource::System);

            return true;
        });
    }

    /**
     * Cancel a draft or active agreement (admin, reason). Refused once money came in (an active contribution), goods
     * were carried in, or a receipt of a tagged PO exists. Tags of POs with no receipt are removed. A cancelled
     * renewal leaves its chain, so the source can be renewed again.
     *
     * @throws TransitionNotAllowed|ValidationException
     */
    public function cancel(InvestmentAgreement $agreement, User $actor, string $reason): InvestmentAgreement
    {
        $reason = self::requiredText($reason, 'reason');

        return DB::transaction(function () use ($agreement, $actor, $reason): InvestmentAgreement {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('cancel', $locked);

            if ($locked->contributions()->active()->exists()) {
                throw new TransitionNotAllowed(__('investments.errors.cancel_has_contributions'));
            }

            if ($locked->carryIn()->exists()) {
                throw new TransitionNotAllowed(__('investments.errors.cancel_has_carry_in'));
            }

            $purchaseOrders = PurchaseOrder::query()->where('investment_agreement_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $receipt = GoodsReceipt::query()->whereIn('purchase_order_id', $purchaseOrders->modelKeys())
                ->where('status', '!=', GoodsReceiptStatus::Cancelled)->with('purchaseOrder:id,number')->first();

            if ($receipt !== null) {
                throw new TransitionNotAllowed(__('investments.errors.cancel_has_receipts', ['receipt' => $receipt->number, 'po' => $receipt->purchaseOrder?->number]));
            }

            foreach ($purchaseOrders as $purchaseOrder) {
                InvestmentPool::writeTag($purchaseOrder, null, null);
                $this->history->event($locked, $locked->status, DocumentHistoryEvent::PurchaseOrderUntagged, $actor, $reason, null, ['purchase_order' => $purchaseOrder->number]);
            }

            $from = $locked->status;
            $meta = array_filter(['renewed_from' => $locked->renewedFrom?->number]);
            $locked->forceFill([
                'status' => InvestmentAgreementStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => $reason,
                'submitted_at' => null,
                'submitted_by' => null,
                'renewed_from_id' => null,
                'chain_root_id' => null,
            ])->save();
            $this->history->record($locked, $from, InvestmentAgreementStatus::Cancelled, $actor, $reason, null, $meta ?: null);

            return $locked;
        });
    }

    /**
     * Renew (G5): a new draft for the same investor from the day after the source ends; share %, principal terms,
     * language and contact copied; the paper fields stay empty (a new signed paper). One renewal per agreement.
     *
     * @throws TransitionNotAllowed
     */
    public function renew(InvestmentAgreement $source, User $actor): InvestmentAgreement
    {
        Gate::forUser($actor)->authorize('renew', $source);

        return DB::transaction(function () use ($source, $actor): InvestmentAgreement {
            $company = $this->lockInvestor($source->company_id);
            $locked = $this->lock($source);
            Gate::forUser($actor)->authorize('renew', $locked);

            if (($renewal = $locked->renewal()->first()) !== null) {
                throw new TransitionNotAllowed(__('investments.errors.already_renewed', ['number' => $renewal->number]));
            }

            if ($locked->ends_on === null) {
                throw new TransitionNotAllowed(__('investments.errors.dates_required'));
            }

            $renewal = InvestmentAgreement::create([
                'number' => DocumentSequence::next('investment_agreement'),
                'status' => InvestmentAgreementStatus::Draft,
                'company_id' => $company->id,
                'created_by' => $actor->id,
                'currency' => 'UZS',
                'profit_basis' => $locked->profit_basis,
                'profit_share_pct' => $locked->profit_share_pct,
                'principal_terms' => $locked->principal_terms,
                'language' => $locked->language,
                'contact_user_id' => $locked->contact_user_id,
                'starts_on' => $locked->ends_on->copy()->addDay(),
                'ends_on' => null,
                'renewed_from_id' => $locked->id,
                'chain_root_id' => $locked->chainRootId(),
            ]);

            $this->history->record($renewal, null, InvestmentAgreementStatus::Draft, $actor, null, null, ['renewed_from' => $locked->number]);
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::Renewed, $actor, null, null, ['renewal' => $renewal->number]);

            return $renewal;
        });
    }

    /**
     * Delete a draft that was never submitted, with its history and scan. Refused while a contribution is linked.
     *
     * @throws TransitionNotAllowed
     */
    public function delete(InvestmentAgreement $agreement, User $actor): void
    {
        DB::transaction(function () use ($agreement, $actor): void {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('delete', $locked);

            if ($locked->contributions()->exists()) {
                throw new TransitionNotAllowed(__('investments.errors.delete_has_contributions'));
            }

            $files = $locked->attachments()->get();
            $locked->statusHistory()->delete();
            $locked->attachments()->delete();
            $locked->delete();

            DB::afterCommit(fn () => $files->each(fn (Attachment $file) => Storage::disk($file->disk)->delete($file->path)));
        });
    }

    /**
     * Upload the scan of the signed paper (G8, optional): pdf / jpg / png on the private disk; replaces the old one.
     *
     * @throws TransitionNotAllowed
     */
    public function uploadScan(InvestmentAgreement $agreement, User $actor, UploadedFile $file): Attachment
    {
        Gate::forUser($actor)->authorize('manageScan', $agreement);
        $config = (array) config('crm.investments.scan');

        if (! $file->isValid() || ! in_array($file->getMimeType(), (array) $config['mimes'], true)) {
            throw new TransitionNotAllowed(__('investments.errors.scan_type'));
        }

        if ($file->getSize() > (int) $config['max_kb'] * 1024) {
            throw new TransitionNotAllowed(__('investments.errors.scan_size', ['mb' => (int) round((int) $config['max_kb'] / 1024)]));
        }

        $disk = (string) $config['disk'];
        $extension = match ($file->getMimeType()) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            default => 'jpg',
        };
        $path = (string) $file->storeAs("investment-agreements/{$agreement->id}", Str::lower((string) Str::ulid()).'.'.$extension, $disk);

        try {
            return DB::transaction(function () use ($agreement, $actor, $file, $disk, $path): Attachment {
                $locked = $this->lock($agreement);
                Gate::forUser($actor)->authorize('manageScan', $locked);
                $old = self::scanOf($locked);

                $attachment = $locked->attachments()->create([
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName() ?: basename($path), 0, 255),
                    'mime' => $file->getMimeType(),
                    'size' => (int) $file->getSize(),
                    'kind' => AttachmentKind::SignedAgreement,
                    'uploaded_by' => $actor->id,
                ]);

                if ($old !== null) {
                    $old->delete();
                    DB::afterCommit(fn () => Storage::disk($old->disk)->delete($old->path));
                }

                $this->history->event($locked, $locked->status, DocumentHistoryEvent::ScanUploaded, $actor, null, null, ['name' => $attachment->original_name]);

                return $attachment;
            });
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    public function removeScan(InvestmentAgreement $agreement, User $actor): void
    {
        DB::transaction(function () use ($agreement, $actor): void {
            $locked = $this->lock($agreement);
            Gate::forUser($actor)->authorize('manageScan', $locked);
            $scan = self::scanOf($locked);

            if ($scan === null) {
                return;
            }

            $scan->delete();
            DB::afterCommit(fn () => Storage::disk($scan->disk)->delete($scan->path));
            $this->history->event($locked, $locked->status, DocumentHistoryEvent::ScanRemoved, $actor, null, null, ['name' => $scan->original_name]);
        });
    }

    public static function scanOf(InvestmentAgreement $agreement): ?Attachment
    {
        return $agreement->attachments()->where('kind', AttachmentKind::SignedAgreement)->latest('id')->first();
    }

    /**
     * Defaults of a new draft (review §2): 50% after tax, principal returned at the end, uz.
     *
     * @return array<string, mixed>
     */
    private static function defaults(): array
    {
        return [
            'language' => (string) config('crm.default_locale', 'uz'),
            'profit_share_pct' => InvestmentAgreement::DEFAULT_PROFIT_SHARE_PCT,
            'principal_terms' => InvestmentPrincipalTerms::ReturnAtEnd,
        ];
    }

    /**
     * The fields present in $data, validated (dates as Y-m-d, money whole UZS, share % 0.01–100 with 2 decimals).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validFields(Company $company, array $data, ?InvestmentAgreement $agreement = null): array
    {
        $fields = [];
        $errors = [];

        if (array_key_exists('language', $data)) {
            in_array($data['language'], (array) config('crm.locales'), true)
                ? $fields['language'] = $data['language']
                : $errors['language'] = __('investments.errors.language');
        }

        if (array_key_exists('contact_user_id', $data)) {
            $contactId = blank($data['contact_user_id']) ? null : (int) $data['contact_user_id'];

            if ($contactId !== null && ! CompanyUser::query()->where('company_id', $company->id)->where('user_id', $contactId)->exists()) {
                $errors['contact_user_id'] = __('investments.errors.contact');
            } else {
                $fields['contact_user_id'] = $contactId;
            }
        }

        if (array_key_exists('committed_amount', $data)) {
            $amount = self::wholeSum($data['committed_amount']);
            $amount === false ? $errors['committed_amount'] = __('investments.errors.amount') : $fields['committed_amount'] = $amount;
        }

        if (array_key_exists('profit_share_pct', $data)) {
            $pct = str_replace([',', ' '], ['.', ''], trim((string) $data['profit_share_pct']));

            if (! preg_match('/^\d{1,3}(\.\d{1,2})?$/', $pct) || (float) $pct <= 0 || (float) $pct > 100) {
                $errors['profit_share_pct'] = __('investments.errors.profit_share_pct');
            } else {
                $fields['profit_share_pct'] = (float) $pct;
            }
        }

        foreach (['starts_on', 'ends_on', 'signed_on'] as $field) {
            if (array_key_exists($field, $data)) {
                try {
                    $fields[$field] = blank($data[$field]) ? null : self::date((string) $data[$field], $field);
                } catch (ValidationException $exception) {
                    $errors[$field] = $exception->errors()[$field][0];
                }
            }
        }

        if (isset($fields['signed_on']) && $fields['signed_on']->gt(today())) {
            $errors['signed_on'] = __('investments.errors.signed_on_future');
        }

        $startsOn = array_key_exists('starts_on', $fields) ? $fields['starts_on'] : $agreement?->starts_on;
        $endsOn = array_key_exists('ends_on', $fields) ? $fields['ends_on'] : $agreement?->ends_on;

        if ($startsOn !== null && $endsOn !== null && $endsOn->lt($startsOn) && ! isset($errors['ends_on'])) {
            $errors['ends_on'] = __('investments.errors.ends_before_starts');
        }

        if (array_key_exists('principal_terms', $data)) {
            $terms = $data['principal_terms'] instanceof InvestmentPrincipalTerms ? $data['principal_terms'] : InvestmentPrincipalTerms::tryFrom((string) $data['principal_terms']);
            $terms === null ? $errors['principal_terms'] = __('investments.errors.principal_terms') : $fields['principal_terms'] = $terms;
        }

        foreach (['paper_number' => 64, 'investor_note' => 5000, 'internal_note' => 5000] as $field => $max) {
            if (array_key_exists($field, $data)) {
                $text = trim((string) $data[$field]);

                if (mb_strlen($text) > $max) {
                    $errors[$field] = __('investments.errors.too_long', ['max' => $max]);
                } else {
                    $fields[$field] = $text === '' ? null : $text;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $fields;
    }

    /**
     * What Submit and Activate need (review §2.1, G8).
     *
     * @throws ValidationException
     */
    private static function assertComplete(InvestmentAgreement $agreement): void
    {
        $errors = [];

        foreach (['starts_on', 'ends_on', 'signed_on', 'paper_number'] as $field) {
            if (blank($agreement->getAttribute($field))) {
                $errors[$field] = __('investments.errors.required');
            }
        }

        if ((float) $agreement->profit_share_pct <= 0 || (float) $agreement->profit_share_pct > 100) {
            $errors['profit_share_pct'] = __('investments.errors.profit_share_pct');
        }

        if ($agreement->starts_on !== null && $agreement->ends_on !== null && $agreement->ends_on->lt($agreement->starts_on)) {
            $errors['ends_on'] = __('investments.errors.ends_before_starts');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The investor row, locked: an investor (is_investor), approved, active (not blocked), not archived (G4).
     *
     * @throws TransitionNotAllowed
     */
    private function lockInvestor(int $companyId): Company
    {
        $company = Company::withTrashed()->whereKey($companyId)->lockForUpdate()->firstOrFail();

        if ($company->trashed() || ! $company->is_investor || ! $company->isRegistrationApproved()) {
            throw new TransitionNotAllowed(__('investments.errors.not_an_investor'));
        }

        if ($company->status === CompanyStatus::Blocked) {
            throw new TransitionNotAllowed(__('investments.errors.investor_blocked'));
        }

        return $company;
    }

    private function lock(InvestmentAgreement $agreement): InvestmentAgreement
    {
        $locked = InvestmentAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new TransitionNotAllowed(__('investments.errors.gone'));
        }

        return $locked;
    }

    /**
     * @throws ValidationException
     */
    private static function date(?string $value, string $field): Carbon
    {
        try {
            if (blank($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                throw new \InvalidArgumentException;
            }

            return Carbon::createFromFormat('!Y-m-d', (string) $value);
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => __('investments.errors.date')]);
        }
    }

    /**
     * Whole UZS from what was typed (digits, spaces allowed); empty = null; anything else = false.
     */
    private static function wholeSum(mixed $value): int|false|null
    {
        $text = preg_replace('/[\s\x{00A0}\x{202F}]/u', '', (string) $value);

        if ($text === '') {
            return null;
        }

        return preg_match('/^\d{1,13}$/', (string) $text) ? (int) $text : false;
    }

    /**
     * @throws ValidationException
     */
    private static function requiredText(string $text, string $field, int $max = 500): string
    {
        $text = trim($text);

        if ($text === '') {
            throw ValidationException::withMessages([$field => __('investments.errors.reason_required')]);
        }

        if (mb_strlen($text) > $max) {
            throw ValidationException::withMessages([$field => __('investments.errors.too_long', ['max' => $max])]);
        }

        return $text;
    }
}
