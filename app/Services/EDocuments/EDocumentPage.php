<?php

namespace App\Services\EDocuments;

/**
 * What one discovery call returned: the documents changed since the cursor and the cursor to store once they are saved.
 */
final readonly class EDocumentPage
{
    /**
     * @param  list<EDocumentData>  $documents
     */
    public function __construct(
        public array $documents,
        public ?string $nextCursor,
    ) {}
}
