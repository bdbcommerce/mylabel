<?php

namespace App\Models;

use App\Enums\ContactPreference;
use App\Enums\OfferDeliveryChoice;
use App\Enums\OfferSource;
use App\Enums\OfferStatus;
use App\Enums\RegistrationStatus;
use App\Enums\SyncState;
use App\Enums\UzRegion;
use App\Models\Concerns\HasDocumentRelations;
use App\Models\Concerns\HasStaffVisibility;
use App\Services\OneC\OfferSync;
use Database\Factories\OfferFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A quote to a client. Accepting it creates an order.
 * Status changes only go through App\Services\Documents\OfferWorkflow.
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'contact_user_id', 'price_agreement_id',
    'price_type_id', 'language', 'offer_template_id', 'public_code', 'is_public', 'source', 'valid_until', 'currency', 'subtotal', 'vat_total', 'total', 'notes', 'external_1c_id',
    'external_1c_number', 'sync_state', 'synced_at', 'archived_at', 'customer_notes', 'delivery_choice', 'delivery_region',
    'delivery_address', 'contact_preference', 'requester_user_id',
])]
class Offer extends Model
{
    /** @use HasFactory<OfferFactory> */
    use HasDocumentRelations, HasFactory, HasStaffVisibility, HasUlids, SoftDeletes;

    public const VISIBILITY_SECTION = 'offers';

    /**
     * Columns whose change is not a change of the offer for 1C (sync bookkeeping, the customer link toggle, and
     * the internal note, which never leaves the CRM: user, 2026-10-20).
     *
     * @var list<string>
     */
    public const NOT_SYNCED_COLUMNS = [
        'notes', 'updated_at', 'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at', 'sync_version', 'synced_version',
        'sync_pending_since', 'sync_attempts', 'sync_next_attempt_at', 'public_code', 'is_public',
    ];

    /**
     * Every change of the offer (create, header, status, archive/restore, delete) marks it "waiting for 1C" and
     * queues a push of its current version (OfferSync). Line changes do the same from OfferItem.
     */
    protected static function booted(): void
    {
        static::saved(function (Offer $offer): void {
            if ($offer->wasRecentlyCreated || array_diff(array_keys($offer->getChanges()), self::NOT_SYNCED_COLUMNS) !== []) {
                app(OfferSync::class)->markChanged($offer);
            }
        });

        static::deleted(fn (Offer $offer) => $offer->isForceDeleting() ? null : app(OfferSync::class)->markChanged($offer));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_until' => 'date',
            'subtotal' => 'decimal:2',
            'vat_total' => 'decimal:2',
            'total' => 'decimal:2',
            'synced_at' => 'datetime',
            'sync_pending_since' => 'datetime',
            'sync_next_attempt_at' => 'datetime',
            'sync_version' => 'integer',
            'synced_version' => 'integer',
            'sync_attempts' => 'integer',
            'archived_at' => 'datetime',
            'is_public' => 'boolean',
            'status' => OfferStatus::class,
            'source' => OfferSource::class,
            'sync_state' => SyncState::class,
            'delivery_choice' => OfferDeliveryChoice::class,
            'delivery_region' => UzRegion::class,
            'contact_preference' => ContactPreference::class,
        ];
    }

    /**
     * A storefront Quote List request (S4).
     */
    public function isFromWebsite(): bool
    {
        return $this->source === OfferSource::Website;
    }

    /**
     * A website draft whose client is a pending (unverified) company: editable with the client fixed, never sent,
     * ordered or pushed to 1C until the company is approved (S4 follow-ups, user 2026-10-31).
     */
    public function awaitsClientVerification(): bool
    {
        $company = $this->relationLoaded('company') ? $this->company : Company::withTrashed()->find($this->company_id);

        return $company !== null && $company->registration_status === RegistrationStatus::Pending;
    }

    /**
     * A website offer of an approved company that 1C doesn't know yet (no 1C id): its push waits until the company
     * is created in 1C (S4 QA D1). Never flagged as a sync problem for the wait itself.
     */
    public function awaitsCompanyInOneC(): bool
    {
        if (! $this->isFromWebsite() || $this->trashed()) {
            return false;
        }

        $company = $this->relationLoaded('company') ? $this->company : Company::withTrashed()->find($this->company_id);

        return $company !== null && $company->registration_status === RegistrationStatus::Approved && blank($company->external_1c_id);
    }

    /**
     * Drafts that came from the website.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function fromWebsite(Builder $query): void
    {
        $query->where('source', OfferSource::Website);
    }

    /**
     * Website drafts nobody owns yet (the "From website" queue of admin and operator, and its sidebar badge).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unassignedWebsiteDraft(Builder $query): void
    {
        $query->where('source', OfferSource::Website)
            ->whereNull('manager_id')
            ->where('status', OfferStatus::Draft)
            ->whereNull('archived_at');
    }

    /**
     * The website visitor who sent the request (may be a pending contact of the company, or not yet a contact).
     *
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    /**
     * A draft the nightly job set aside for being untouched (not a status; restorable to an ordinary draft).
     */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Offers shown in the normal list: everything except archived drafts.
     */
    #[Scope]
    protected function notArchived(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    #[Scope]
    protected function archived(Builder $query): void
    {
        $query->whereNotNull('archived_at');
    }

    /**
     * The offers list search for one spelling of the term (number or client), shared with the top-bar search (S9)
     * so both always match the same offers. Callers OR it over SearchTerm::variants().
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function listSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('number'), 'like', "%{$term}%")
            ->orWhereIn($query->qualifyColumn('company_id'), Company::query()->search($term)->select('id')));
    }

    /**
     * A sent offer whose validity has run out but the daily expiry job hasn't picked up yet.
     */
    public function isOverdue(): bool
    {
        return $this->status === OfferStatus::Sent
            && $this->valid_until !== null
            && $this->valid_until->lt(today());
    }

    /**
     * The customer link path segment: the readable offer number, then the random code. Only the code is checked.
     */
    public function publicSlug(): ?string
    {
        return $this->public_code === null ? null : $this->number.'-'.$this->public_code;
    }

    public function publicUrl(): ?string
    {
        return $this->public_code === null ? null : route('offers.public', ['link' => $this->publicSlug()]);
    }

    /**
     * Whether the customer link opens anything at all: generated, Public ticked, sent once, not archived/deleted.
     * What it shows (the offer or a closed notice) depends on the status.
     */
    public function hasLiveLink(): bool
    {
        return $this->public_code !== null
            && $this->is_public
            && $this->status !== OfferStatus::Draft
            && ! $this->isArchived()
            && ! $this->trashed();
    }

    /**
     * Link state for the CRM pill: none, waiting (draft), live, off (Public unticked), closed (decided).
     */
    public function linkState(): string
    {
        return match (true) {
            $this->public_code === null => 'none',
            ! $this->is_public => 'off',
            $this->status === OfferStatus::Draft => 'waiting',
            $this->status === OfferStatus::Sent => 'live',
            default => 'closed',
        };
    }

    /**
     * @return BelongsTo<PriceType, $this>
     */
    public function priceType(): BelongsTo
    {
        return $this->belongsTo(PriceType::class);
    }

    /**
     * @return BelongsTo<OfferTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(OfferTemplate::class, 'offer_template_id')->withTrashed();
    }

    /**
     * @return HasMany<OfferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OfferItem::class)->orderBy('line_no');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contact_user_id');
    }

    /**
     * @return BelongsTo<PriceAgreement, $this>
     */
    public function priceAgreement(): BelongsTo
    {
        return $this->belongsTo(PriceAgreement::class);
    }

    /**
     * The order this offer became when accepted (one offer, at most one order).
     *
     * @return HasOne<Order, $this>
     */
    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }

    /**
     * The tender this offer is the bid of (S15: one offer per tender, tenders.offer_id unique). While linked, staff
     * "Create order" is refused for everyone: the order comes from the tender's Won or from the customer link.
     *
     * @return HasOne<Tender, $this>
     */
    public function tender(): HasOne
    {
        return $this->hasOne(Tender::class);
    }

    public function isLinkedToTender(): bool
    {
        return Tender::query()->where('offer_id', $this->getKey())->exists();
    }
}
