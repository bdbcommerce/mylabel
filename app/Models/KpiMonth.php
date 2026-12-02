<?php

namespace App\Models;

use Database\Factories\KpiMonthFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A KPI month (S15a review §3.3): YYYY-MM in Asia/Tashkent. Closed in order, only after it ended, never reopened
 * (App\Services\Kpi\KpiMonthClose); the snapshot freezes what the month showed at close.
 */
#[Fillable(['period', 'closed_at', 'closed_by', 'self_closed', 'snapshot', 'warnings'])]
class KpiMonth extends Model
{
    /** @use HasFactory<KpiMonthFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'self_closed' => 'boolean',
            'snapshot' => 'array',
            'warnings' => 'array',
        ];
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return HasMany<KpiEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(KpiEntry::class, 'period', 'period');
    }
}
