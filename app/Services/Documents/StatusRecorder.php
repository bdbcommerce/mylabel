<?php

namespace App\Services\Documents;

use App\Enums\DocumentHistoryEvent;
use App\Enums\StatusChangeSource;
use App\Models\DocumentStatusHistory;
use App\Models\User;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes the one document_status_history row every status change (and creation, from null) gets.
 * The source defaults to user (a user given) or system (none); pass it explicitly for other sources,
 * e.g. a client accepting through the customer link (no user), with structured $meta.
 */
class StatusRecorder
{
    /**
     * $event names a status change whose plain from → to says too little (e.g. a purchase order auto-approved).
     *
     * @param  array<string, mixed>|null  $meta
     */
    public function record(Model $document, ?BackedEnum $from, BackedEnum $to, ?User $user, ?string $comment = null, ?StatusChangeSource $source = null, ?array $meta = null, ?DocumentHistoryEvent $event = null): DocumentStatusHistory
    {
        return $document->statusHistory()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'event' => $event,
            'user_id' => $user?->id,
            'source' => $source ?? self::defaultSource($user),
            'comment' => $comment,
            'meta' => $meta,
            'created_at' => now(),
        ]);
    }

    /**
     * A non-status event (archive, restore, auto-delete) on a document whose status stays $status.
     *
     * @param  array<string, mixed>|null  $meta
     */
    public function event(Model $document, BackedEnum $status, DocumentHistoryEvent $event, ?User $user, ?string $comment = null, ?StatusChangeSource $source = null, ?array $meta = null): DocumentStatusHistory
    {
        return $document->statusHistory()->create([
            'from_status' => $status->value,
            'to_status' => $status->value,
            'event' => $event,
            'user_id' => $user?->id,
            'source' => $source ?? self::defaultSource($user),
            'comment' => $comment,
            'meta' => $meta,
            'created_at' => now(),
        ]);
    }

    private static function defaultSource(?User $user): StatusChangeSource
    {
        return $user === null ? StatusChangeSource::System : StatusChangeSource::User;
    }
}
