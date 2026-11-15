<?php

namespace App\Services\Stir;

/**
 * Looks a company up by its STIR (9-digit tax id) in an external registry. The real API is to be provided by the
 * user; bind an implementation in AppServiceProvider by config('services.stir.driver').
 */
interface StirLookup
{
    /**
     * False while no external API is configured (the Mini App then asks for the company name itself).
     */
    public function isConfigured(): bool;

    /**
     * The company behind a STIR, or null when the registry doesn't know it (or isn't configured).
     */
    public function find(string $stir): ?StirLookupResult;
}
