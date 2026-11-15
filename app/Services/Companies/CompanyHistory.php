<?php

namespace App\Services\Companies;

use App\Enums\CompanyStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\DocumentStatusHistory;
use App\Models\User;
use App\Services\Documents\StatusRecorder;

/**
 * The company's change log (S8 spec §4.2 / §7) in document_status_history (morph alias company): status changes
 * (created, blocked, unblocked) and events on an unchanged status — field_changed with meta {field, old, new} (shown
 * as old struck → new bold), contacts added / detached, default contact, archive / restore, 1C link. Values in meta
 * are display text (names, amounts), so the history reads the same after a price type or manager is renamed.
 */
class CompanyHistory
{
    /**
     * Fields shown under the "Terms and risk" history chip.
     */
    public const TERMS_FIELDS = ['price_type', 'credit_limit', 'payment_terms_days', 'status', 'bank_account', 'manager', 'contract_type', 'types'];

    public function __construct(private StatusRecorder $recorder) {}

    public function created(Company $company, ?User $actor, ?string $comment = null, ?StatusChangeSource $source = null): DocumentStatusHistory
    {
        return $this->recorder->record($company, null, $company->status ?? CompanyStatus::Active, $actor, $comment, $source);
    }

    public function statusChanged(Company $company, CompanyStatus $from, CompanyStatus $to, ?User $actor, ?string $comment = null): DocumentStatusHistory
    {
        return $this->recorder->record($company, $from, $to, $actor, $comment, meta: ['field' => 'status']);
    }

    /**
     * One changed field. Nothing is written when old and new read the same.
     */
    public function fieldChanged(Company $company, string $field, mixed $old, mixed $new, ?User $actor, ?string $comment = null, ?StatusChangeSource $source = null): ?DocumentStatusHistory
    {
        $old = self::text($old);
        $new = self::text($new);

        if ($old === $new) {
            return null;
        }

        return $this->event($company, DocumentHistoryEvent::FieldChanged, $actor, $comment, ['field' => $field, 'old' => $old, 'new' => $new], $source);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function event(Company $company, DocumentHistoryEvent $event, ?User $actor, ?string $comment = null, ?array $meta = null, ?StatusChangeSource $source = null): DocumentStatusHistory
    {
        return $this->recorder->event($company, $company->status ?? CompanyStatus::Active, $event, $actor, $comment, $source, $meta);
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null, $value === '' => null,
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \BackedEnum => (string) $value->value,
            default => (string) $value,
        };
    }
}
