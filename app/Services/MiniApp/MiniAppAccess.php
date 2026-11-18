<?php

namespace App\Services\MiniApp;

use App\Enums\CompanyType;
use App\Enums\RegistrationStatus;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Stir\StirLookup;
use Illuminate\Support\Collection;

/**
 * What a Telegram person may see in the Mini App (user, 2026-10-21; first version, backend authorisation only).
 *
 * State: phone_required (no verified phone yet, share contact in the bot first) → registration_form → pending
 * ("under consideration") → approved, or rejected (may submit again). Staff get "staff" and no sections.
 *
 * Sections come from the types of the approved companies the person is an active contact of:
 * buyer → catalog, quote requests, own offers and orders; supplier → own purchase orders; transport → deliveries
 * (coming soon); other → nothing extra. Every approved person gets their profile and the manager contact.
 */
class MiniAppAccess
{
    public const STATE_PHONE_REQUIRED = 'phone_required';

    public const STATE_FORM = 'registration_form';

    public const STATE_PENDING = 'pending';

    public const STATE_REJECTED = 'rejected';

    public const STATE_APPROVED = 'approved';

    public const STATE_STAFF = 'staff';

    /**
     * @var array<string, list<string>>
     */
    public const SECTIONS_BY_TYPE = [
        'buyer' => ['catalog', 'quote_requests', 'offers', 'orders'],
        'supplier' => ['purchase_orders'],
        'transport' => ['deliveries'],
        'other' => [],
    ];

    /**
     * @var list<string>
     */
    public const COMMON_SECTIONS = ['profile', 'manager_contact'];

    /**
     * Sections shown but not built yet.
     *
     * @var list<string>
     */
    public const COMING_SOON = ['deliveries'];

    public function __construct(private StirLookup $stirLookup) {}

    public function stateFor(?User $user): string
    {
        if ($user === null || blank($user->phone) || $user->telegram_chat_id === null) {
            return self::STATE_PHONE_REQUIRED;
        }

        if ($user->isStaff()) {
            return self::STATE_STAFF;
        }

        if ($this->approvedCompanies($user)->isNotEmpty()) {
            return self::STATE_APPROVED;
        }

        return match ($this->latestRegistration($user)?->status) {
            RegistrationStatus::Pending => self::STATE_PENDING,
            RegistrationStatus::Rejected => self::STATE_REJECTED,
            default => self::STATE_FORM,
        };
    }

    /**
     * Approved companies the user is an active contact of; a blocked one too (S8, user 2026-11-06: a block only stops
     * new documents, the contacts keep seeing their offers and orders).
     *
     * @return Collection<int, Company>
     */
    public function approvedCompanies(User $user): Collection
    {
        return $user->companies()
            ->where('companies.registration_status', RegistrationStatus::Approved)
            ->orderByDesc('company_user.is_primary')
            ->orderBy('companies.id')
            ->get();
    }

    /**
     * Ids of the user's approved companies of one type (e.g. buyer companies for "own offers").
     *
     * @return list<int>
     */
    public function companyIdsFor(User $user, CompanyType $type): array
    {
        return $this->approvedCompanies($user)
            ->filter(fn (Company $company): bool => (bool) $company->getAttribute($type->column()))
            ->pluck('id')
            ->all();
    }

    /**
     * @return list<array{key: string, available: bool}>
     */
    public function sectionsFor(?User $user): array
    {
        if ($this->stateFor($user) !== self::STATE_APPROVED) {
            return [];
        }

        $keys = $this->approvedCompanies($user)
            ->flatMap(fn (Company $company): array => collect($company->types())
                ->flatMap(fn (CompanyType $type): array => self::SECTIONS_BY_TYPE[$type->value])
                ->all())
            ->merge(self::COMMON_SECTIONS)
            ->unique()
            ->values();

        return $keys->map(fn (string $key): array => ['key' => $key, 'available' => ! in_array($key, self::COMING_SOON, true)])->all();
    }

    public function allows(?User $user, string $section): bool
    {
        return collect($this->sectionsFor($user))->contains(fn (array $entry): bool => $entry['key'] === $section && $entry['available']);
    }

    public function latestRegistration(User $user): ?CompanyRegistration
    {
        return $user->companyRegistrations()->with('company')->latest('id')->first();
    }

    /**
     * Everything the Mini App needs to render its first screen.
     *
     * @return array<string, mixed>
     */
    public function describe(TelegramAccount $account, ?User $user): array
    {
        $state = $this->stateFor($user);
        $registration = $user !== null ? $this->latestRegistration($user) : null;
        $companies = $state === self::STATE_APPROVED ? $this->approvedCompanies($user) : collect();
        $manager = $companies->first()?->manager;

        return [
            'state' => $state,
            'locale' => app()->getLocale(),
            'telegram_user' => [
                'id' => $account->telegram_user_id,
                'first_name' => $account->first_name,
                'last_name' => $account->last_name,
                'username' => $account->username,
            ],
            'user' => $user !== null && $state !== self::STATE_PHONE_REQUIRED ? ['name' => $user->name, 'phone' => $user->phone] : null,
            'registration' => $registration === null || $state === self::STATE_STAFF ? null : [
                'id' => $registration->id,
                'status' => $registration->status->value,
                'full_name' => $registration->full_name,
                'tax_id' => $registration->tax_id,
                'company_name' => $registration->company?->legal_name ?? $registration->company_name,
                'company_types' => $registration->company_types,
                'joined_existing_company' => $registration->joined_existing_company,
                'rejection_reason' => $registration->rejection_reason,
                'submitted_at' => $registration->created_at?->toIso8601String(),
                'reviewed_at' => $registration->reviewed_at?->toIso8601String(),
            ],
            'companies' => $companies->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->displayName(),
                'tax_id' => $company->tax_id,
                'types' => array_map(fn (CompanyType $type): string => $type->value, $company->types()),
            ])->values()->all(),
            'sections' => $this->sectionsFor($user),
            'manager' => $manager === null ? null : ['name' => $manager->name, 'phone' => $manager->clientFacingPhone()],
            'company_types' => array_map(fn (CompanyType $type): array => ['value' => $type->value, 'label' => $type->label()], CompanyType::general()),
            'stir_lookup_configured' => $this->stirLookup->isConfigured(),
        ];
    }
}
