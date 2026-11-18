<?php

namespace App\Models;

use App\Enums\CompanyType;
use App\Enums\RegistrationRejectReason;
use App\Enums\RegistrationSource;
use App\Enums\RegistrationStatus;
use Database\Factories\CompanyRegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A person's Mini App request to become a contact of a company (new, or an existing one with the same STIR).
 */
#[Fillable([
    'user_id', 'telegram_account_id', 'company_id', 'full_name', 'tax_id', 'company_name', 'company_types',
    'joined_existing_company', 'stir_lookup', 'status', 'reviewed_by', 'reviewed_at', 'rejection_reason',
    'rejection_reason_code', 'stir_confirmed_by', 'stir_confirmed_at', 'source', 'lead_id', 'wants_dealer_prices',
])]
class CompanyRegistration extends Model
{
    /** @use HasFactory<CompanyRegistrationFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_types' => 'array',
            'joined_existing_company' => 'boolean',
            'wants_dealer_prices' => 'boolean',
            'stir_lookup' => 'array',
            'status' => RegistrationStatus::class,
            'reviewed_at' => 'datetime',
            'rejection_reason_code' => RegistrationRejectReason::class,
            'stir_confirmed_at' => 'datetime',
            'source' => RegistrationSource::class,
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', RegistrationStatus::Pending);
    }

    /**
     * @return list<CompanyType>
     */
    public function types(): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $type): ?CompanyType => CompanyType::tryFrom((string) $type),
            (array) $this->company_types,
        ), fn (?CompanyType $type): bool => $type !== null && $type !== CompanyType::Investor));
    }

    public function isPending(): bool
    {
        return $this->status === RegistrationStatus::Pending;
    }

    /**
     * A storefront Quote List request by an unknown visitor (S4).
     */
    public function isFromWebsite(): bool
    {
        return $this->source === RegistrationSource::Website;
    }

    /**
     * The website lead created with this registration (S4).
     *
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * The person's lead: the website lead, else the lead of their Telegram account.
     */
    public function personLead(): ?Lead
    {
        return $this->lead ?? $this->telegramAccount?->lead;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    /**
     * @return BelongsTo<TelegramAccount, $this>
     */
    public function telegramAccount(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Who ticked "I checked that this company exists" when approving an unconfirmed STIR.
     *
     * @return BelongsTo<User, $this>
     */
    public function stirConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stir_confirmed_by');
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }
}
