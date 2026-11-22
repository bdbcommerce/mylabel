<?php

namespace App\Services\EDocuments;

use App\Enums\EDocumentStatus;
use App\Enums\EDocumentSubtype;
use App\Enums\EDocumentType;
use Carbon\CarbonImmutable;

/**
 * One e-document as a driver reads it from its operator, already normalised: type and status mapped, times converted
 * to the app time zone (Asia/Tashkent). statusKnown = false: the operator's raw status was not recognised; the
 * document is kept as waiting and the run logs it (review §10).
 */
final readonly class EDocumentData
{
    public function __construct(
        public string $operatorDocumentId,
        public EDocumentType $type,
        public string $number,
        public EDocumentStatus $status,
        public ?string $rawStatus = null,
        public bool $statusKnown = true,
        public EDocumentSubtype $subtype = EDocumentSubtype::Original,
        public ?string $roamingId = null,
        public ?CarbonImmutable $documentDate = null,
        public ?string $buyerTaxId = null,
        public ?string $buyerName = null,
        public ?string $contractNumber = null,
        public ?CarbonImmutable $contractDate = null,
        public ?float $total = null,
        public ?CarbonImmutable $sentAt = null,
        public ?CarbonImmutable $actionAt = null,
        public bool $actionDateOnly = false,
        public ?string $rejectionReason = null,
        public ?string $correctsRef = null,
        public ?string $url = null,
    ) {}
}
