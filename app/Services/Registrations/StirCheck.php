<?php

namespace App\Services\Registrations;

use App\Models\CompanyRegistration;
use App\Services\Stir\StirLookup;
use App\Services\Stir\StirLookupResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The STIR registry check of a Mini App registration (telegram-intake mockup, screen 3). The outcome is stored in
 * company_registrations.stir_lookup as {status, checked_at, ...the registry data}: status found | not_found | failed
 * (the service was down) | not_configured (no lookup API set up yet). A failure never blocks a registration.
 */
class StirCheck
{
    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    public const FAILED = 'failed';

    public const NOT_CONFIGURED = 'not_configured';

    public const NOT_CHECKED = 'not_checked';

    /**
     * A website request without a STIR (S4): nothing to check; staff must enter the STIR before approving.
     */
    public const NO_STIR = 'no_stir';

    public function __construct(private StirLookup $stirLookup) {}

    /**
     * @return array{status: string, checked_at: string, result: StirLookupResult|null}
     */
    public function check(string $stir): array
    {
        if (! $this->stirLookup->isConfigured()) {
            return ['status' => self::NOT_CONFIGURED, 'checked_at' => now()->toIso8601String(), 'result' => null];
        }

        try {
            $result = $this->stirLookup->find($stir);
        } catch (Throwable $exception) {
            Log::warning('STIR lookup failed.', ['error' => $exception->getMessage()]);

            return ['status' => self::FAILED, 'checked_at' => now()->toIso8601String(), 'result' => null];
        }

        return ['status' => $result !== null ? self::FOUND : self::NOT_FOUND, 'checked_at' => now()->toIso8601String(), 'result' => $result];
    }

    /**
     * The stored form of a check.
     *
     * @param  array{status: string, checked_at: string, result: StirLookupResult|null}  $check
     * @return array<string, mixed>
     */
    public static function toStored(array $check): array
    {
        return array_merge($check['result']?->toArray() ?? [], ['status' => $check['status'], 'checked_at' => $check['checked_at']]);
    }

    /**
     * "Check STIR again" on a registration (any status; it only refreshes the badge).
     */
    public function recheck(CompanyRegistration $registration): CompanyRegistration
    {
        $check = blank($registration->tax_id) ? self::noStir() : $this->check($registration->tax_id);
        $registration->forceFill(['stir_lookup' => self::toStored($check)])->save();

        return $registration;
    }

    /**
     * The stored outcome for a request with no STIR.
     *
     * @return array{status: string, checked_at: string, result: null}
     */
    public static function noStir(): array
    {
        return ['status' => self::NO_STIR, 'checked_at' => now()->toIso8601String(), 'result' => null];
    }

    public static function statusOf(CompanyRegistration $registration): string
    {
        if (blank($registration->tax_id)) {
            return self::NO_STIR;
        }

        $stored = (array) ($registration->stir_lookup ?? []);

        return $stored['status'] ?? (filled($stored['legal_name'] ?? null) ? self::FOUND : self::NOT_CHECKED);
    }
}
