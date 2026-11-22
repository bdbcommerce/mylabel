<?php

namespace App\Models\Concerns;

use App\Enums\EDocumentStatus;
use App\Models\EDocument;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A host of e-documents (S13b): a delivery or a client invoice. eDocuments = every linked one (the panel list),
 * currentEDocuments = the one per type that decides the badge.
 */
trait HasEDocuments
{
    /**
     * @return MorphMany<EDocument, $this>
     */
    public function eDocuments(): MorphMany
    {
        return $this->morphMany(EDocument::class, 'linkable');
    }

    /**
     * @return MorphMany<EDocument, $this>
     */
    public function currentEDocuments(): MorphMany
    {
        return $this->morphMany(EDocument::class, 'linkable')->where('is_current', true);
    }

    /**
     * Hosts whose own current e-document of some type was rejected by the client.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withRejectedEDocument(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('id'), self::rejectedEDocumentHostIds());
    }

    /**
     * Sub-query: ids of this model's hosts with a current rejected e-document.
     *
     * @return Builder<EDocument>
     */
    public static function rejectedEDocumentHostIds(): Builder
    {
        return EDocument::query()
            ->where('linkable_type', (new static)->getMorphClass())
            ->where('is_current', true)
            ->where('status', EDocumentStatus::Rejected)
            ->select('linkable_id');
    }
}
