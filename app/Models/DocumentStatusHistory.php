<?php

namespace App\Models;

use App\Enums\DocumentHistoryEvent;
use App\Enums\StatusChangeSource;
use Database\Factories\DocumentStatusHistoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Append-only log of status changes for every document type (polymorphic).
 */
#[Fillable([
    'documentable_type', 'documentable_id', 'from_status', 'to_status', 'event', 'user_id', 'source', 'comment',
    'meta', 'created_at',
])]
#[Table('document_status_history')]
class DocumentStatusHistory extends Model
{
    /** @use HasFactory<DocumentStatusHistoryFactory> */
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
            'created_at' => 'datetime',
            'source' => StatusChangeSource::class,
            'event' => DocumentHistoryEvent::class,
            'meta' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function documentable(): MorphTo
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
}
