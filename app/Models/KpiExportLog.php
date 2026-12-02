<?php

namespace App\Models;

use Database\Factories\KpiExportLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One download of a KPI export (S15a spec §9): month, file (summary / ledger), format, who, when. Written by
 * App\Services\Kpi\KpiExport::files().
 */
#[Fillable(['period', 'file', 'format', 'user_id'])]
class KpiExportLog extends Model
{
    /** @use HasFactory<KpiExportLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
