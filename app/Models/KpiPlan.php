<?php

namespace App\Models;

use App\Enums\KpiCode;
use App\Services\Kpi\KpiAccess;
use Database\Factories\KpiPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A KPI target for one person (or the company row, user null) and month (S15a review §6). Written only through
 * App\Services\Kpi\KpiPlans (kpi.manage, change log, closed months refused).
 */
#[Fillable(['user_id', 'kpi_code', 'period', 'target', 'created_by', 'updated_by'])]
class KpiPlan extends Model
{
    /** @use HasFactory<KpiPlanFactory> */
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
            'target' => 'decimal:2',
        ];
    }

    /**
     * U6: own plans only; admin + finance all (the company row included).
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
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
