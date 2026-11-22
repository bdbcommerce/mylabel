<?php

namespace App\Services\EDocuments\Drivers;

use App\Services\EDocuments\EDocumentData;
use App\Services\EDocuments\EDocumentException;
use App\Services\EDocuments\EDocumentPage;
use Carbon\CarbonImmutable;

/**
 * A read-only e-document operator (S13b Q4). Operators are config entries (config/e_documents.php) read by
 * ConfiguredEDocumentDriver; tests use FakeEDocumentDriver. Drivers only read: they never send, sign, reject or annul
 * anything. Calls throw EDocumentException on failure; the message never contains the token.
 */
interface EDocumentDriver
{
    /**
     * The operator key (config/e_documents.php drivers.*), stored on e_documents.operator.
     */
    public function operator(): string;

    public function label(): string;

    /**
     * Base URL and token present.
     */
    public function isConfigured(): bool;

    /**
     * What the mapping lacks ("list.path is missing", …); [] = usable. A driver with problems is skipped by the sync
     * and named on the sync page.
     *
     * @return list<string>
     */
    public function mappingProblems(): array;

    /**
     * Our outgoing documents (types in scope, operator drafts skipped) changed since $cursor, or since $since on the
     * first run (no cursor yet). Reads every page; the returned cursor is stored only after the documents are saved.
     *
     * @throws EDocumentException
     */
    public function changedSince(?string $cursor, CarbonImmutable $since): EDocumentPage;

    /**
     * One document by the operator's id, null when the operator no longer has it.
     *
     * @throws EDocumentException
     */
    public function find(string $operatorDocumentId): ?EDocumentData;
}
