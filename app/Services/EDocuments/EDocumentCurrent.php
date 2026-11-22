<?php

namespace App\Services\EDocuments;

use App\Enums\EDocumentStatus;
use App\Enums\EDocumentType;
use App\Models\EDocument;
use Carbon\CarbonInterface;

/**
 * Keeps e_documents.is_current right for one host (review §4): per host and type, the latest document by the
 * operator's sent time that is not cancelled decides the badge (a document re-sent after a rejection replaces the
 * rejected one). Called after every link, unlink and status change of a host's documents.
 */
class EDocumentCurrent
{
    public static function refresh(?string $linkableType, ?string $linkableId): void
    {
        if ($linkableType === null || $linkableId === null) {
            return;
        }

        $documents = EDocument::query()->where('linkable_type', $linkableType)->where('linkable_id', $linkableId)->get();
        $current = [];

        foreach (EDocumentType::cases() as $type) {
            $latest = $documents
                ->filter(fn (EDocument $document): bool => $document->type === $type && $document->status !== EDocumentStatus::Cancelled)
                ->sortByDesc(fn (EDocument $document): string => self::sortKey($document))
                ->first();

            if ($latest !== null) {
                $current[] = $latest->id;
            }
        }

        EDocument::query()->where('linkable_type', $linkableType)->where('linkable_id', $linkableId)
            ->whereNotIn('id', $current)->where('is_current', true)->update(['is_current' => false]);

        if ($current !== []) {
            EDocument::query()->whereIn('id', $current)->where('is_current', false)->update(['is_current' => true]);
        }
    }

    /**
     * Sent time (else document date, else when the CRM saw it), then the ULID as a tie-break.
     */
    private static function sortKey(EDocument $document): string
    {
        /** @var CarbonInterface|null $at */
        $at = $document->sent_at ?? $document->document_date ?? $document->created_at;

        return ($at?->format('YmdHis') ?? '00000000000000').$document->id;
    }
}
