<?php

namespace App\Services\Companies;

use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\CompanyRegistration;
use Illuminate\Support\Collection;

/**
 * The duplicate check of New company (S8 decision 8, spec §3): a STIR (or a foreign company's country + registration
 * number) already used by a company, archived ones and Mini App/website registrations waiting for review included.
 * Rejected registrations don't count. The most serious match wins: an approved company, then an archived one, then a
 * pending registration.
 */
class CompanyDuplicates
{
    public const APPROVED = 'approved';

    public const ARCHIVED = 'archived';

    public const PENDING = 'pending';

    /**
     * Digits only, spaces and dashes stripped.
     */
    public static function normalizeStir(?string $stir): string
    {
        return (string) preg_replace('/\D+/', '', (string) $stir);
    }

    /**
     * A STIR is 9 digits (a company) or 14 (a sole trader's PINFL).
     */
    public static function isStirShaped(string $stir): bool
    {
        return preg_match('/^(\d{9}|\d{14})$/', $stir) === 1;
    }

    /**
     * @return array{kind: string, company: ?Company, registration: ?CompanyRegistration}|null
     */
    public function forStir(string $stir): ?array
    {
        $stir = self::normalizeStir($stir);

        if ($stir === '') {
            return null;
        }

        $companies = Company::withTrashed()->with('manager:id,name')->where('tax_id', $stir)
            ->where('registration_status', '!=', RegistrationStatus::Rejected)->orderBy('id')->get();

        $registration = CompanyRegistration::pending()->where('tax_id', $stir)->orderBy('id')->first();

        return $this->classify($companies, $registration);
    }

    /**
     * @return array{kind: string, company: ?Company, registration: ?CompanyRegistration}|null
     */
    public function forForeign(string $country, string $registrationNo): ?array
    {
        $registrationNo = trim($registrationNo);

        if ($country === '' || $registrationNo === '') {
            return null;
        }

        $companies = Company::withTrashed()->with('manager:id,name')
            ->where('country', strtoupper($country))->where('foreign_registration_no', $registrationNo)->orderBy('id')->get();

        return $this->classify($companies, null);
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return array{kind: string, company: ?Company, registration: ?CompanyRegistration}|null
     */
    private function classify($companies, ?CompanyRegistration $registration): ?array
    {
        $approved = $companies->first(fn (Company $company): bool => ! $company->trashed() && $company->isRegistrationApproved());

        if ($approved !== null) {
            return ['kind' => self::APPROVED, 'company' => $approved, 'registration' => null];
        }

        $archived = $companies->first(fn (Company $company): bool => $company->trashed());

        if ($archived !== null) {
            return ['kind' => self::ARCHIVED, 'company' => $archived, 'registration' => null];
        }

        $pendingCompany = $companies->first(fn (Company $company): bool => $company->registration_status === RegistrationStatus::Pending);

        if ($pendingCompany !== null || $registration !== null) {
            $registration ??= $pendingCompany?->registrations()->pending()->latest('id')->first();

            return ['kind' => self::PENDING, 'company' => $pendingCompany, 'registration' => $registration];
        }

        return null;
    }
}
