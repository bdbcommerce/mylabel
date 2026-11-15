<?php

namespace App\Services\Companies;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\Order;
use App\Models\User;
use App\Services\Contacts\ParticipantRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Company contacts (S8 review §3, spec §5). A contact is a user; name, phone and email belong to the person and are
 * the same in every company they are a contact of; role, position and "can order" belong to the link. Rules:
 * - one user per person: a phone/email that already belongs to a participant links that person (never a second
 *   user); a staff user's number is refused (never staff + participant);
 * - a Telegram-verified phone is the person's sign-in number: read-only here;
 * - detaching deletes one link through the model (never a bulk detach(), which skips the primary-company hooks);
 *   the user and their Telegram link stay; participant roles are re-synced;
 * - the default contact is an active contact; detaching it asks for another (or none when nobody is left).
 * Every add, detach, default and primary change is written to the company's history.
 */
class CompanyContacts
{
    public const NEW = 'new';

    public const PERSON = 'person';

    public const STAFF = 'staff';

    public const HERE = 'here';

    public function __construct(private CompanyHistory $history, private ParticipantRoles $roles) {}

    /**
     * Digits only; a 9-digit local mobile gets the 998 country code (+998 placeholders, spec §5).
     */
    public static function normalizePhone(?string $phone): string
    {
        $digits = User::normalizePhone((string) $phone);

        return strlen($digits) === 9 ? '998'.$digits : $digits;
    }

    /**
     * Who a phone or email belongs to, as seen from this company.
     *
     * @return array{state: string, user: ?User}
     */
    public function lookup(Company $company, ?string $phone, ?string $email = null): array
    {
        $digits = self::normalizePhone($phone);
        $user = strlen($digits) >= 9 ? User::where('phone', $digits)->first() : null;
        $user ??= filled($email) ? User::where('email', trim((string) $email))->first() : null;

        return match (true) {
            $user === null => ['state' => self::NEW, 'user' => null],
            $user->isStaff() => ['state' => self::STAFF, 'user' => $user],
            CompanyUser::where('company_id', $company->id)->where('user_id', $user->id)->exists() => ['state' => self::HERE, 'user' => $user],
            default => ['state' => self::PERSON, 'user' => $user],
        };
    }

    /**
     * Add a new person or link an existing one.
     *
     * @param  array{phone: string, name?: ?string, email?: ?string, contact_role?: ?string, position?: ?string, work_phone?: ?string, can_order?: bool}  $data
     *
     * @throws ValidationException
     */
    public function add(Company $company, User $actor, array $data): User
    {
        Gate::forUser($actor)->authorize('update', $company);

        return DB::transaction(function () use ($company, $actor, $data): User {
            $found = $this->lookup($company, $data['phone'] ?? null, $data['email'] ?? null);

            if ($found['state'] === self::STAFF) {
                throw ValidationException::withMessages(['contact.phone' => __('companies.contacts.errors.staff')]);
            }

            if ($found['state'] === self::HERE) {
                throw ValidationException::withMessages(['contact.phone' => __('companies.contacts.errors.already_here')]);
            }

            $user = $found['user'] ?? $this->newPerson($data);

            CompanyUser::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'contact_role' => ContactRole::tryFrom((string) ($data['contact_role'] ?? '')) ?? ContactRole::Other,
                'position' => filled($data['position'] ?? null) ? trim((string) $data['position']) : null,
                'can_order' => (bool) ($data['can_order'] ?? true),
                'status' => ContactStatus::Active,
            ]);

            $this->roles->sync($user->refresh());

            if ($company->default_contact_user_id === null) {
                $company->forceFill(['default_contact_user_id' => $user->id])->save();
            }

            $this->history->event($company, DocumentHistoryEvent::ContactAdded, $actor, meta: ['contact' => $user->name, 'linked_existing' => $found['user'] !== null]);

            return $user;
        });
    }

    /**
     * Name, phone, email and work phone: they change for every company the person is in.
     *
     * @param  array{name: string, phone?: ?string, email?: ?string, work_phone?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function updatePerson(Company $company, User $actor, User $contact, array $data): User
    {
        Gate::forUser($actor)->authorize('update', $company);
        $this->ensureContact($company, $contact);

        if ($contact->isStaff()) {
            throw ValidationException::withMessages(['person.phone' => __('companies.contacts.errors.staff')]);
        }

        $values = [
            'name' => trim($data['name']),
            'email' => filled($data['email'] ?? null) ? trim((string) $data['email']) : null,
            'work_phone' => filled($data['work_phone'] ?? null) ? self::normalizePhone($data['work_phone']) : null,
        ];

        // The Telegram-verified phone is the person's sign-in number (S8 review §3): never changed here.
        if ($contact->phone_verified_at === null) {
            $values['phone'] = filled($data['phone'] ?? null) ? self::normalizePhone($data['phone']) : null;

            if ($values['phone'] !== null && User::where('phone', $values['phone'])->whereKeyNot($contact->id)->exists()) {
                throw ValidationException::withMessages(['person.phone' => __('companies.contacts.errors.phone_taken')]);
            }
        }

        if ($values['email'] !== null && User::where('email', $values['email'])->whereKeyNot($contact->id)->exists()) {
            throw ValidationException::withMessages(['person.email' => __('companies.contacts.errors.email_taken')]);
        }

        $contact->forceFill($values)->save();

        return $contact;
    }

    /**
     * Role, position and "can order" at this company.
     *
     * @param  array{contact_role: string, position?: ?string, can_order?: bool}  $data
     */
    public function updateLink(Company $company, User $actor, User $contact, array $data): CompanyUser
    {
        Gate::forUser($actor)->authorize('update', $company);
        $link = $this->ensureContact($company, $contact);

        $link->fill([
            'contact_role' => ContactRole::tryFrom($data['contact_role']) ?? ContactRole::Other,
            'position' => filled($data['position'] ?? null) ? trim((string) $data['position']) : null,
            'can_order' => (bool) ($data['can_order'] ?? true),
        ])->save();

        return $link;
    }

    public function makeDefault(Company $company, User $actor, User $contact): void
    {
        Gate::forUser($actor)->authorize('update', $company);
        $this->ensureContact($company, $contact);

        $old = $company->defaultContact?->name;
        $company->makeDefaultContact($contact);
        $this->history->event($company, DocumentHistoryEvent::DefaultContactChanged, $actor, meta: ['old' => $old, 'new' => $contact->name]);
    }

    /**
     * Make this company the person's one primary company (User::makePrimaryCompany(), the only supported way).
     */
    public function makePrimary(Company $company, User $actor, User $contact): void
    {
        Gate::forUser($actor)->authorize('update', $company);
        $this->ensureContact($company, $contact);

        $contact->makePrimaryCompany($company);
        $this->history->event($company, DocumentHistoryEvent::PrimaryCompanyChanged, $actor, meta: ['contact' => $contact->name]);
    }

    /**
     * Remove one contact link. Detaching the default contact needs the new default (another active contact), unless
     * nobody is left.
     *
     * @throws ValidationException
     */
    public function detach(Company $company, User $actor, User $contact, ?int $newDefaultUserId = null): void
    {
        Gate::forUser($actor)->authorize('update', $company);

        DB::transaction(function () use ($company, $actor, $contact, $newDefaultUserId): void {
            $link = $this->ensureContact($company, $contact);
            $isDefault = (int) $company->default_contact_user_id === $contact->id;
            $others = $company->contacts()->whereKeyNot($contact->id)->pluck('users.id');

            if ($isDefault && $others->isNotEmpty() && ! $others->contains($newDefaultUserId)) {
                throw ValidationException::withMessages(['newDefault' => __('companies.contacts.errors.new_default_required')]);
            }

            // One model delete: CompanyUser::deleted promotes another primary company for the person.
            $link->delete();

            if ($isDefault) {
                $company->forceFill(['default_contact_user_id' => $others->isEmpty() ? null : $newDefaultUserId])->save();
            }

            $this->roles->sync($contact->refresh());
            $this->history->event($company, DocumentHistoryEvent::ContactDetached, $actor, meta: [
                'contact' => $contact->name,
                'new_default' => $isDefault && $others->isNotEmpty() ? User::find($newDefaultUserId)?->name : null,
            ]);
        });
    }

    /**
     * Open documents addressed to the contact (the detach warning): draft offers and new orders.
     *
     * @return array{offers: int, orders: int}
     */
    public function addressedDocuments(Company $company, User $contact): array
    {
        return [
            'offers' => Offer::where('company_id', $company->id)->where('contact_user_id', $contact->id)->where('status', OfferStatus::Draft)->count(),
            'orders' => Order::where('company_id', $company->id)->where('contact_user_id', $contact->id)->where('status', OrderStatus::New)->count(),
        ];
    }

    private function ensureContact(Company $company, User $contact): CompanyUser
    {
        $link = CompanyUser::where('company_id', $company->id)->where('user_id', $contact->id)->where('status', ContactStatus::Active)->first();

        if ($link === null) {
            throw ValidationException::withMessages(['contact' => __('companies.contacts.errors.not_a_contact')]);
        }

        return $link;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function newPerson(array $data): User
    {
        $phone = self::normalizePhone($data['phone'] ?? null);

        if (blank($data['name'] ?? null)) {
            throw ValidationException::withMessages(['contact.name' => __('companies.contacts.errors.name_required')]);
        }

        $user = new User;
        $user->forceFill([
            'name' => mb_substr(trim((string) $data['name']), 0, 255),
            'email' => filled($data['email'] ?? null) ? trim((string) $data['email']) : null,
            'password' => Hash::make(Str::password(40)),
            'phone' => $phone !== '' ? $phone : null,
            'phone_verified_at' => null,
            'work_phone' => filled($data['work_phone'] ?? null) ? self::normalizePhone($data['work_phone']) : null,
        ])->save();

        return $user;
    }
}
