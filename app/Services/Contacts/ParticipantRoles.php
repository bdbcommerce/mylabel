<?php

namespace App\Services\Contacts;

use App\Enums\CompanyType;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\User;

/**
 * The one rule for a contact's participant roles (user, 2026-10-24: "sync roles + guard"): a person gets the
 * participant role of every type of every approved company they are an active contact of, blocked ones included (S8,
 * user 2026-11-06: a block only stops new documents) (buyer → customer,
 * supplier → supplier; transport / other have none yet), and nothing else. With several companies that is the union.
 *
 * Used by registration approval (RegistrationReview), the lead page (LeadWorkflow) and the client card's types
 * (Clients\Show). Staff users are never given participant roles (a user can't hold both kinds); their roles are
 * left alone.
 */
class ParticipantRoles
{
    /**
     * The participant roles the user should hold now.
     *
     * @return list<string>
     */
    public function expectedFor(User $user): array
    {
        return $user->companies()
            ->where('companies.registration_status', RegistrationStatus::Approved)
            ->get()
            ->flatMap(fn (Company $company): array => $company->types())
            ->map(fn (CompanyType $type): ?string => $type->participantRole())
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Make the user's participant roles match expectedFor(). Returns the roles they hold afterwards.
     *
     * @return list<string>
     */
    public function sync(User $user): array
    {
        if ($user->isStaff()) {
            return $user->getRoleNames()->values()->all();
        }

        $expected = $this->expectedFor($user);
        $current = $user->getRoleNames()->sort()->values()->all();

        if ($current !== $expected) {
            $user->syncRoles($expected);
        }

        return $expected;
    }

    /**
     * Re-sync every contact of a company (after its types changed).
     */
    public function syncCompany(Company $company): void
    {
        $company->contacts()->get()->each(fn (User $user) => $this->sync($user));
    }
}
