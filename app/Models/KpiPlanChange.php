<?php

namespace App\Models;

use App\Enums\KpiCode;
use App\Services\Kpi\KpiAccess;
use Database\Factories\KpiPlanChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One logged KPI plan change (S15a review §6): old → new target, who, when, and the reason once the month started.
 */
#[Fillable(['user_id', 'kpi_code', 'period', 'old_target', 'new_target', 'reason', 'after_start', 'changed_by'])]
class KpiPlanChange extends Model
{
    /** @use HasFactory<KpiPlanChangeFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kpi_code' => KpiCode::class,
            'old_target' => 'decimal:2',
            'new_target' => 'decimal:2',
            'after_start' => 'boolean',
        ];
    }

    /**
     * The affected employee reads the changes of their own plans; admin + finance read all (U6).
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

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
