<?php

namespace App\Services\Stir;

/**
 * What a STIR registry returned for one company.
 */
final readonly class StirLookupResult
{
    /**
     * @param  array<string, mixed>  $raw  the registry's own fields, kept on the registration for review
     */
    public function __construct(
        public string $stir,
        public string $legalName,
        public ?string $address = null,
        public ?string $director = null,
        public array $raw = [],
    ) {}

    /**
     * @return array{stir: string, legal_name: string, address: ?string, director: ?string, raw: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'stir' => $this->stir,
            'legal_name' => $this->legalName,
            'address' => $this->address,
            'director' => $this->director,
            'raw' => $this->raw,
        ];
    }
}
