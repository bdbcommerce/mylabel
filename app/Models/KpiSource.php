<?php

namespace App\Models;

use App\Enums\KpiCause;
use App\Enums\KpiCode;
use App\Enums\KpiTrigger;
use Database\Factories\KpiSourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A KPI ledger source (S15a Part A review §5.1): an order or a service-ticket invoice, with what is counted now, its
 * open streak and the dirty mark set by the business hooks. Written only by App\Services\Kpi\{KpiDirty,KpiEvaluator}.
 */
#[Fillable([
    'source_type', 'source_id', 'kpi_code', 'company_id', 'service_ticket_id', 'counted_amount', 'counted_net', 'streak',
    'streak_user_id', 'streak_user_name', 'streak_opening', 'last_plus_period', 'last_plus_entry_id', 'seq', 'dirty_at',
    'dirty_trigger', 'dirty_by', 'dirty_cause', 'dirty_cause_text', 'dirty_payment_id', 'evaluated_at',
])]
class KpiSource extends Model
{
    /** @use HasFactory<KpiSourceFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kpi_code' => KpiCode::class,
            'counted_amount' => 'decimal:2',
            'counted_net' => 'decimal:2',
            'streak' => 'integer',
            'streak_opening' => 'boolean',
            'seq' => 'integer',
            'dirty_at' => 'datetime',
            'dirty_trigger' => KpiTrigger::class,
            'dirty_cause' => KpiCause::class,
            'evaluated_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function source(): MorphTo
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
     * @return BelongsTo<ServiceTicket, $this>
     */
    public function serviceTicket(): BelongsTo
    {
        return $this->belongsTo(ServiceTicket::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function streakUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'streak_user_id');
    }

    /**
     * @return HasMany<KpiEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(KpiEntry::class);
    }
}
