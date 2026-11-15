<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\ContactStatus;
use App\Services\Settings\CompanyDetails;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    use HasRoles {
        assignRole as protected assignSpatieRole;
        syncRoles as protected syncSpatieRoles;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'telegram_linked_at' => 'datetime',
            'phone_verified_at' => 'datetime',
        ];
    }

    /**
     * Companies this participant (customer/supplier contact) acts for: active links only (a Mini App registration
     * waiting for approval is a pending link, see companyLinks()).
     *
     * @return BelongsToMany<Company, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)
            ->using(CompanyUser::class)
            ->withPivot(['id', 'contact_role', 'position', 'is_primary', 'can_order', 'status'])
            ->wherePivot('status', ContactStatus::Active->value)
            ->withTimestamps();
    }

    /**
     * Every company link of this contact, pending ones included.
     *
     * @return HasMany<CompanyUser, $this>
     */
    public function companyLinks(): HasMany
    {
        return $this->hasMany(CompanyUser::class);
    }

    /**
     * The Telegram person record (assistant bot / main-profile chats) linked to this user.
     *
     * @return HasOne<TelegramAccount, $this>
     */
    public function telegramAccount(): HasOne
    {
        return $this->hasOne(TelegramAccount::class);
    }

    /**
     * @return HasMany<CompanyRegistration, $this>
     */
    public function companyRegistrations(): HasMany
    {
        return $this->hasMany(CompanyRegistration::class);
    }

    public function isStaff(): bool
    {
        return $this->getRoleNames()->intersect(config('crm.staff_roles'))->isNotEmpty();
    }

    /**
     * Make a company this contact's one primary company, attaching the contact to it if needed.
     *
     * This is the only supported way to change the primary company: it clears the flag on the contact's other
     * companies before setting it, in one transaction, so the unique `company_user.primary_user_id` index never trips.
     */
    public function makePrimaryCompany(Company $company): void
    {
        DB::transaction(function () use ($company): void {
            $this->companies()->syncWithoutDetaching([$company->getKey()]);

            CompanyUser::query()
                ->where('user_id', $this->getKey())
                ->where('company_id', '!=', $company->getKey())
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            CompanyUser::query()
                ->where('user_id', $this->getKey())
                ->where('company_id', $company->getKey())
                ->update(['is_primary' => true]);
        });

        $this->unsetRelation('companies');
    }

    /**
     * Companies this sales manager owns as account manager.
     *
     * @return HasMany<Company, $this>
     */
    public function managedCompanies(): HasMany
    {
        return $this->hasMany(Company::class, 'manager_id');
    }

    /**
     * @return HasMany<Lead, $this>
     */
    public function managedLeads(): HasMany
    {
        return $this->hasMany(Lead::class, 'manager_id');
    }

    /**
     * @return HasMany<Offer, $this>
     */
    public function managedOffers(): HasMany
    {
        return $this->hasMany(Offer::class, 'manager_id');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function managedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'manager_id');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function assignedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'assigned_user_id');
    }

    /**
     * @return HasMany<Delivery, $this>
     */
    public function assignedDeliveries(): HasMany
    {
        return $this->hasMany(Delivery::class, 'assigned_user_id');
    }

    /**
     * @return HasMany<ServiceTicket, $this>
     */
    public function technicianServiceTickets(): HasMany
    {
        return $this->hasMany(ServiceTicket::class, 'technician_id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function assignedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'assignee_id');
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function authoredTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'author_id');
    }

    /**
     * @return HasMany<DocumentStatusHistory, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(DocumentStatusHistory::class);
    }

    /**
     * The interface language from the user's profile, or the app default.
     */
    public function preferredLocale(): string
    {
        return in_array($this->locale, config('crm.locales'), true) ? $this->locale : config('crm.default_locale');
    }

    /**
     * The phone shown to clients for this staff member: the work phone, else the company phone from Settings
     * (digits only). The Telegram-verified phone is personal and never shown.
     */
    public function clientFacingPhone(): ?string
    {
        return filled($this->work_phone) ? $this->work_phone : CompanyDetails::current()->phoneDigits();
    }

    /**
     * Where this staff member lands after sign-in: a user whose only staff role is delivery opens their deliveries
     * (S10, decision 8 of 2026-11-11); everyone else the dashboard.
     */
    public function crmHomeUrl(): string
    {
        $staffRoles = $this->getRoleNames()->intersect(config('crm.staff_roles'))->values()->all();

        return $staffRoles === ['delivery'] ? route('crm.deliveries') : route('crm.dashboard');
    }

    public function hasTelegram(): bool
    {
        return $this->telegram_chat_id !== null;
    }

    /**
     * Reduce a phone number to digits only ("+7 (999) 123-45-67" → "79991234567").
     */
    public static function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone);
    }

    /**
     * Find the user owning a phone number. Tries an exact digits match first,
     * then a unique match on the last 9 digits, so local formats ("0771…")
     * still find an internationally stored number ("996771…").
     */
    public static function findByPhone(string $phone): ?self
    {
        $digits = self::normalizePhone($phone);

        if (strlen($digits) < 9) {
            return null;
        }

        $exactMatch = self::where('phone', $digits)->first();

        if ($exactMatch !== null) {
            return $exactMatch;
        }

        $suffixMatches = self::where('phone', 'like', '%'.substr($digits, -9))->limit(2)->get();

        return $suffixMatches->count() === 1 ? $suffixMatches->first() : null;
    }

    /**
     * @param  mixed  ...$roles
     */
    public function assignRole(...$roles): static
    {
        $this->ensureRolesDoNotMixStaffAndParticipants(
            $this->getRoleNames()->merge($this->roleNamesFrom($roles))
        );

        return $this->assignSpatieRole(...$roles);
    }

    /**
     * @param  mixed  ...$roles
     */
    public function syncRoles(...$roles): static
    {
        $this->ensureRolesDoNotMixStaffAndParticipants($this->roleNamesFrom($roles));

        return $this->syncSpatieRoles(...$roles);
    }

    /**
     * @param  array<int, mixed>  $roles
     * @return Collection<int, string>
     */
    private function roleNamesFrom(array $roles): Collection
    {
        return collect($roles)
            ->flatten()
            ->filter()
            ->map(fn (mixed $role): string => $role instanceof RoleContract ? $role->name : (string) $role);
    }

    /**
     * @param  Collection<int, string>  $roleNames
     */
    private function ensureRolesDoNotMixStaffAndParticipants(Collection $roleNames): void
    {
        $hasStaffRole = $roleNames->intersect(config('crm.staff_roles'))->isNotEmpty();
        $hasParticipantRole = $roleNames->intersect(config('crm.participant_roles'))->isNotEmpty();

        if ($hasStaffRole && $hasParticipantRole) {
            throw new InvalidArgumentException('A user cannot hold both staff and participant (customer/supplier) roles.');
        }
    }
}
