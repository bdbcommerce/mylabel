<?php

namespace App\Models;

use App\Enums\PriceAgreementStatus;
use App\Enums\SyncState;
use App\Models\Concerns\HasDocumentRelations;
use Carbon\CarbonInterface;
use Database\Factories\PriceAgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Per-client agreed prices valid for a period; overrides the price type on new offers/orders (S8). Stored statuses
 * stay draft / active / expired / cancelled; "Waiting for activation" (a draft with submitted_at) and "Scheduled"
 * (active, starting later) are labels derived here (displayState()). Not sent to 1C (S8 decision 6).
 */
#[Fillable([
    'number', 'status', 'company_id', 'manager_id', 'created_by', 'approved_by', 'approved_at', 'valid_from',
    'valid_to', 'currency', 'notes', 'external_1c_id', 'external_1c_number', 'sync_state', 'synced_at',
    'submitted_at', 'submitted_by', 'copied_from_id', 'reminder_sent_at',
])]
class PriceAgreement extends Model
{
    /** @use HasFactory<PriceAgreementFactory> */
    use HasDocumentRelations, HasFactory, HasUlids, SoftDeletes;

    /**
     * Lines more than this percentage below the client's price-type price are flagged (S8 decision 13; no block).
     */
    public const WARN_BELOW_PCT = 20;

    /**
     * Default and longest validity in months (S8 decision 4): end = start + N months - 1 day.
     */
    public const DEFAULT_MONTHS = 12;

    public const MAX_MONTHS = 24;

    /**
     * Days before the end the manager is reminded (S8 decision 12); the page shows the notice from 30 days out.
     */
    public const REMINDER_DAYS = 14;

    public const ENDING_SOON_DAYS = 30;

    /**
     * The derived labels shown instead of the stored status (list chips, badges).
     */
    public const STATES = ['draft', 'waiting', 'scheduled', 'active', 'expired', 'cancelled'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'synced_at' => 'datetime',
            'status' => PriceAgreementStatus::class,
            'sync_state' => SyncState::class,
        ];
    }

    /**
     * The default end date for a start date: + 12 months - 1 day (4 Nov 2026 → 3 Nov 2027).
     */
    public static function defaultValidTo(CarbonInterface $from): CarbonInterface
    {
        return $from->copy()->addMonthsNoOverflow(self::DEFAULT_MONTHS)->subDay();
    }

    /**
     * The latest end date allowed: + 24 months - 1 day.
     */
    public static function maxValidTo(CarbonInterface $from): CarbonInterface
    {
        return $from->copy()->addMonthsNoOverflow(self::MAX_MONTHS)->subDay();
    }

    public function isDraft(): bool
    {
        return $this->status === PriceAgreementStatus::Draft;
    }

    public function isWaiting(): bool
    {
        return $this->isDraft() && $this->submitted_at !== null;
    }

    public function isScheduled(?CarbonInterface $on = null): bool
    {
        return $this->status === PriceAgreementStatus::Active && $this->valid_from->gt(($on ?? today())->copy()->startOfDay());
    }

    /**
     * Active and covering the day (default today).
     */
    public function isInForce(?CarbonInterface $on = null): bool
    {
        $day = ($on ?? today())->copy()->startOfDay();

        return $this->status === PriceAgreementStatus::Active && $this->valid_from->lte($day) && $this->valid_to->gte($day);
    }

    /**
     * draft | waiting | scheduled | active | expired | cancelled.
     */
    public function displayState(): string
    {
        return match (true) {
            $this->isWaiting() => 'waiting',
            $this->isScheduled() => 'scheduled',
            default => $this->status->value,
        };
    }

    public function stateLabel(): string
    {
        return __('agreements.states.'.$this->displayState());
    }

    public function stateTone(): string
    {
        return match ($this->displayState()) {
            'waiting' => 'warn',
            'scheduled' => 'info',
            'active' => 'ok',
            'cancelled' => 'bad',
            default => 'muted',
        };
    }

    /**
     * Days until the end for an active agreement ending within 30 days (0 = ends today), else null.
     */
    public function endsInDays(): ?int
    {
        if ($this->status !== PriceAgreementStatus::Active) {
            return null;
        }

        $days = (int) today()->diffInDays($this->valid_to->copy()->startOfDay(), false);

        return $days >= 0 && $days <= self::ENDING_SOON_DAYS ? $days : null;
    }

    /**
     * Active agreements whose range overlaps [from, to] (cancelled and expired ones never count, S8 E9).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overlapping(Builder $query, CarbonInterface $from, CarbonInterface $to): void
    {
        $query->where('status', PriceAgreementStatus::Active)
            ->where('valid_from', '<', $to->copy()->addDay()->toDateString())
            ->where('valid_to', '>=', $from->toDateString());
    }

    /**
     * Drafts submitted for activation (the admins' sidebar badge).
     *
     * @param  Builder<self>  $query
     */
    /**
     * The price agreements list search for one spelling of the term (number or client, archived clients too), shared
     * with the top-bar search (S9). Callers OR it over SearchTerm::variants().
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function listSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $query) => $query
            ->where($query->qualifyColumn('number'), 'like', "%{$term}%")
            ->orWhereIn($query->qualifyColumn('company_id'), Company::withTrashed()->search($term)->select('id')));
    }

    #[Scope]
    protected function waiting(Builder $query): void
    {
        $query->where('status', PriceAgreementStatus::Draft)->whereNotNull('submitted_at');
    }

    /**
     * @return HasMany<PriceAgreementItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PriceAgreementItem::class)->orderBy('line_no');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<PriceAgreement, $this>
     */
    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_id')->withTrashed();
    }

    /**
     * @return HasMany<PriceAgreement, $this>
     */
    public function copies(): HasMany
    {
        return $this->hasMany(self::class, 'copied_from_id');
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
