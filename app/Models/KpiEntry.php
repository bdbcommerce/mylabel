<?php

namespace App\Models;

use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiEntryKind;
use App\Enums\KpiPeriodReason;
use App\Enums\KpiTrigger;
use App\Services\Kpi\KpiAccess;
use Database\Factories\KpiEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * One KPI ledger row (S15a Part A review §2, §5.1): a plus or a minus for one source and KPI code, credited to the
 * streak's user (null = company total only). Append-only: written once by App\Services\Kpi\KpiEvaluator; the model
 * refuses an update or a delete, and so does the database (kpi_entries triggers). Opening rows (no period) are excluded
 * from every total.
 */
#[Fillable([
    'kpi_source_id', 'kpi_code', 'source_type', 'source_id', 'seq', 'streak', 'service_ticket_id', 'company_id',
    'user_id', 'user_name', 'amount', 'amount_net', 'kind', 'period', 'reason', 'cause', 'cause_text', 'payment_id',
    'payment_number', 'new_client', 'event_at', 'bank_date',
    'reverses_entry_id', 'trigger', 'caused_by', 'self_caused', 'meta',
])]
class KpiEntry extends Model
{
    /** @use HasFactory<KpiEntryFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('KPI ledger rows are append-only.'));
        static::deleting(fn (): never => throw new LogicException('KPI ledger rows are append-only.'));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kpi_code' => KpiCode::class,
            'seq' => 'integer',
            'streak' => 'integer',
            'amount' => 'decimal:2',
            'amount_net' => 'decimal:2',
            'kind' => KpiEntryKind::class,
            'reason' => KpiPeriodReason::class,
            'cause' => KpiCause::class,
            'new_client' => 'boolean',
            'event_at' => 'datetime',
            'bank_date' => 'date',
            'trigger' => KpiTrigger::class,
            'self_caused' => 'boolean',
            'meta' => 'array',
        ];
    }

    /**
     * Rows that count in totals (not opening).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->where($query->qualifyColumn('kind'), '!=', KpiEntryKind::Opening->value)->whereNotNull($query->qualifyColumn('period'));
    }

    /**
     * U6: each employee reads only their own rows; admin + finance read all; no kpi.view = nothing.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->can('kpi.view')) {
            $query->whereRaw('1 = 0');

            return;
        }

        if (! KpiAccess::seesAll($user)) {
            $query->where($query->qualifyColumn('user_id'), $user->id);
        }
    }

    public function isPlus(): bool
    {
        return (float) $this->amount > 0;
    }

    /**
     * @return BelongsTo<KpiSource, $this>
     */
    public function kpiSource(): BelongsTo
    {
        return $this->belongsTo(KpiSource::class);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
    {
        return $this->morphTo();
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
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<ServiceTicket, $this>
     */
    public function serviceTicket(): BelongsTo
    {
        return $this->belongsTo(ServiceTicket::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function causer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caused_by');
    }
}
