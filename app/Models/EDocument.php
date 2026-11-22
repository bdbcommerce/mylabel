<?php

namespace App\Models;

use App\Enums\EDocumentLinkSource;
use App\Enums\EDocumentStatus;
use App\Enums\EDocumentSubtype;
use App\Enums\EDocumentType;
use App\Services\Search\SearchTerm;
use Carbon\CarbonInterface;
use Database\Factories\EDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * An outgoing e-document (e-faktura / e-act / e-TTN) read from an operator (S13b, read only: the CRM never sends,
 * signs or changes it). Linked to the delivery or client invoice it belongs to (linkable) by the matcher or by hand
 * (App\Services\EDocuments\EDocumentLinks). Status changes come only from the operator (EDocumentSync); every change
 * goes to document_status_history. Badges on the host use the current document per host and type (is_current).
 */
#[Fillable([
    'operator', 'operator_document_id', 'operator_refs', 'roaming_id', 'type', 'subtype', 'number', 'number_key',
    'document_date', 'buyer_tax_id', 'buyer_name', 'company_id', 'contract_number', 'contract_date', 'total', 'status',
    'operator_status', 'sent_at', 'signed_at', 'rejected_at', 'cancelled_at', 'action_date_only', 'rejection_reason',
    'corrects_ref', 'superseded_by_id', 'operator_url', 'linkable_type', 'linkable_id', 'link_source', 'linked_by',
    'linked_at', 'blocked_links', 'is_current', 'tracking_stopped_at', 'last_checked_at',
])]
#[Table('e_documents')]
class EDocument extends Model
{
    /** @use HasFactory<EDocumentFactory> */
    use HasFactory, HasUlids;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'operator_refs' => 'array',
            'type' => EDocumentType::class,
            'subtype' => EDocumentSubtype::class,
            'status' => EDocumentStatus::class,
            'link_source' => EDocumentLinkSource::class,
            'document_date' => 'date',
            'contract_date' => 'date',
            'total' => 'decimal:2',
            'sent_at' => 'datetime',
            'signed_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'action_date_only' => 'boolean',
            'linked_at' => 'datetime',
            'blocked_links' => 'array',
            'is_current' => 'boolean',
            'tracking_stopped_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    /**
     * The delivery or client invoice the document belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function linkable(): MorphTo
    {
        return $this->morphTo();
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
    public function linker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'linked_by');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    /**
     * @return MorphMany<DocumentStatusHistory, $this>
     */
    public function statusHistory(): MorphMany
    {
        return $this->morphMany(DocumentStatusHistory::class, 'documentable');
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unmatched(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('linkable_id'));
    }

    /**
     * Rows the scheduled poll still reads: waiting and not stopped.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function tracked(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), EDocumentStatus::Waiting)->whereNull($query->qualifyColumn('tracking_stopped_at'));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function trackingStopped(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), EDocumentStatus::Waiting)->whereNotNull($query->qualifyColumn('tracking_stopped_at'));
    }

    /**
     * The current (badge-deciding) documents of one host.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function currentFor(Builder $query, Model $host): void
    {
        $query->where('linkable_type', $host->getMorphClass())->where('linkable_id', $host->getKey())->where('is_current', true);
    }

    /**
     * The e-documents list search: number, buyer STIR or name, the company.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function listSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('number'), 'like', "%{$term}%")
            ->orWhere($query->qualifyColumn('buyer_tax_id'), 'like', "%{$term}%")
            ->orWhere(fn (Builder $query) => SearchTerm::like($query, 'buyer_name', $term))
            ->orWhereIn($query->qualifyColumn('company_id'), Company::query()->search($term)->select('id')));
    }

    public function isLinked(): bool
    {
        return $this->linkable_id !== null;
    }

    public function isTrackingStopped(): bool
    {
        return $this->status === EDocumentStatus::Waiting && $this->tracking_stopped_at !== null;
    }

    /**
     * The client's signature or rejection time (null while waiting / cancelled).
     */
    public function actionAt(): ?CarbonInterface
    {
        return match ($this->status) {
            EDocumentStatus::Signed => $this->signed_at,
            EDocumentStatus::Rejected => $this->rejected_at,
            EDocumentStatus::Cancelled => $this->cancelled_at,
            default => null,
        };
    }

    /**
     * dd.mm.yyyy HH:MM in Tashkent, or the date only when the operator gave no time (review §9).
     */
    public static function formatTime(?CarbonInterface $at, ?bool $dateOnly = false): ?string
    {
        if ($at === null) {
            return null;
        }

        return $at->copy()->timezone(config('app.timezone'))->format($dateOnly ? 'd.m.Y' : 'd.m.Y H:i');
    }

    public function blocksHost(Model $host): bool
    {
        return in_array(self::hostKey($host), $this->blocked_links ?? [], true);
    }

    public static function hostKey(Model $host): string
    {
        return $host->getMorphClass().':'.$host->getKey();
    }
}
