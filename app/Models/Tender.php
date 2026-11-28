<?php

namespace App\Models;

use App\Enums\TenderLostReason;
use App\Enums\TenderStatus;
use App\Models\Concerns\HasStaffVisibility;
use Database\Factories\TenderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A tender (e.g. a state procurement lot) the company bids on, answered with one linked offer (S15 Q1). A tracking
 * card: no number of its own (the portal lot no. is the key, else the title), no lines. Visible to its manager and its
 * creator, admin all (HasStaffVisibility, config crm.document_visibility.tenders). Statuses and every rule live in
 * App\Services\Tenders\TenderWorkflow; tenders are never deleted.
 */
#[Fillable([
    'company_id', 'title', 'platform', 'external_ref', 'deadline_at', 'amount', 'manager_id', 'created_by', 'offer_id',
    'status', 'lost_reason', 'lost_reason_text', 'winner_name', 'winner_price', 'cancel_reason', 'portal_contract_ref',
    'notes', 'reminded_3d_at', 'reminded_1d_at', 'reminded_3h_at',
])]
class Tender extends Model
{
    /** @use HasFactory<TenderFactory> */
    use HasFactory, HasStaffVisibility, SoftDeletes;

    public const VISIBILITY_SECTION = 'tenders';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deadline_at' => 'datetime',
            'amount' => 'decimal:2',
            'winner_price' => 'decimal:2',
            'status' => TenderStatus::class,
            'lost_reason' => TenderLostReason::class,
            'reminded_3d_at' => 'datetime',
            'reminded_1d_at' => 'datetime',
            'reminded_3h_at' => 'datetime',
        ];
    }

    /**
     * Won, lost or cancelled: read-only except the portal contract no. and the notes (review §1.6).
     */
    public function isFinal(): bool
    {
        return in_array($this->status, [TenderStatus::Won, TenderStatus::Lost, TenderStatus::Cancelled], true);
    }

    /**
     * The list and top-bar search (spec screen 2): title, lot no. (contains), platform, client name / STIR.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function listSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('title'), 'like', "%{$term}%")
            ->orWhere($query->qualifyColumn('external_ref'), 'like', "%{$term}%")
            ->orWhere($query->qualifyColumn('platform'), 'like', "%{$term}%")
            ->orWhereIn($query->qualifyColumn('company_id'), Company::withTrashed()->search($term)->select('id')));
    }

    /**
     * The key people quote: the portal lot no., else the title (spec D34).
     */
    public function key(): string
    {
        return filled($this->external_ref) ? (string) $this->external_ref : (string) $this->title;
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Offer, $this>
     */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }

    /**
     * @return MorphMany<Task, $this>
     */
    public function tasks(): MorphMany
    {
        return $this->morphMany(Task::class, 'taskable');
    }

    /**
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
