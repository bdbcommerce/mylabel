<?php

namespace App\Services\Stir;

/**
 * Placeholder until the user provides the external STIR API (STIR_LOOKUP_DRIVER empty): never finds anything.
 */
class NotConfiguredStirLookup implements StirLookup
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function find(string $stir): ?StirLookupResult
    {
        return null;
    }
}
