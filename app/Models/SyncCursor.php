<?php

namespace App\Models;

use App\Enums\IntegrationSystem;
use Database\Factories\SyncCursorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Where polling of one entity from an external system last stopped.
 */
#[Fillable([
    'system', 'entity', 'cursor', 'last_synced_at', 'last_error',
])]
class SyncCursor extends Model
{
    /** @use HasFactory<SyncCursorFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_synced_at' => 'datetime',
            'system' => IntegrationSystem::class,
        ];
    }
}
