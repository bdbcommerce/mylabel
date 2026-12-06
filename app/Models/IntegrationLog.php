<?php

namespace App\Models;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\SyncTrigger;
use App\Services\System\SecretScrubber;
use Database\Factories\IntegrationLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One inbound/outbound call to 1C, Telegram or OCR, with its idempotency key and outcome. A 1C sync run
 * (operation "sync.{type}") also records its trigger, timing and created/updated/failed counts.
 */
#[Fillable([
    'system', 'direction', 'entity_type', 'entity_id', 'operation', 'idempotency_key', 'status', 'attempts',
    'http_status', 'request', 'response', 'error', 'trigger', 'triggered_by', 'started_at', 'finished_at',
    'records_created', 'records_updated', 'records_failed',
])]
class IntegrationLog extends Model
{
    /** @use HasFactory<IntegrationLogFactory> */
    use HasFactory;

    /**
     * Credentials never reach the table (S16 QA fix 1): the error text and every string in the request / response
     * bodies go through SecretScrubber on every save.
     */
    protected static function booted(): void
    {
        static::saving(function (IntegrationLog $log): void {
            foreach (['error', 'request', 'response'] as $field) {
                if ($log->isDirty($field) && $log->getAttribute($field) !== null) {
                    $log->setAttribute($field, SecretScrubber::value($log->getAttribute($field)));
                }
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'request' => 'array',
            'response' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'records_created' => 'integer',
            'records_updated' => 'integer',
            'records_failed' => 'integer',
            'system' => IntegrationSystem::class,
            'direction' => IntegrationDirection::class,
            'status' => IntegrationLogStatus::class,
            'trigger' => SyncTrigger::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
