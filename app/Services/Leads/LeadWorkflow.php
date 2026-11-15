<?php

namespace App\Services\Leads;

use App\Enums\CompanyStatus;
use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\LeadStatus;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\Contacts\ParticipantRoles;
use App\Services\Pricing\DefaultPriceType;
use App\Services\Telegram\TelegramLocale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lead page commands (user, 2026-10-23; telegram-intake mockup screen 2). Every command needs leads.manage and a lead
 * the actor may see, re-reads the lead under a row lock and records history:
 *
 * - take: an unassigned open lead gets the actor as manager (event "assigned"); whoever loses the race is told who
 *   took it. assign: the same with a chosen admin / sales manager (admin only).
 * - createCompany: a new approved client company (price type "Client") managed by the lead's manager (else the
 *   actor), the Telegram person attached as an active contact (created if needed, Telegram linked); lead converted.
 * - linkCompany: the same with an existing company. Participant roles follow the contact's companies (ParticipantRoles).
 * - markLost: reason required.
 *
 * While the person's Mini App registration is pending, creating or linking a company is refused: the registration
 * review does that, so nobody makes a duplicate by hand.
 */
class LeadWorkflow
{
    public function take(Lead $lead, User $actor): Lead
    {
        return $this->assign($lead, $actor, $actor);
    }

    public function assign(Lead $lead, User $actor, User $manager): Lead
    {
        // Only the permission here: the row is re-checked under the lock, so whoever lost a Take race is told who won
        // (the lead is no longer "unassigned", hence no longer visible to them).
        if (! $actor->can('leads.manage')) {
            throw new AuthorizationException;
        }

        if (! $manager->is($actor) && ! $actor->hasRole('admin')) {
            throw new AuthorizationException;
        }

        if (! $manager->hasAnyRole(['admin', 'sales-manager'])) {
            throw ValidationException::withMessages(['lead' => __('leads.errors.manager')]);
        }

        return DB::transaction(function () use ($lead, $actor, $manager): Lead {
            $locked = $this->lockOpen($lead);

            if ($locked->manager_id !== null && $manager->is($actor)) {
                throw ValidationException::withMessages(['lead' => __('leads.errors.already_taken', ['name' => $locked->manager?->name ?? '—'])]);
            }

            $locked->forceFill(['manager_id' => $manager->id])->save();
            $locked->statusHistory()->create([
                'from_status' => $locked->status->value,
                'to_status' => $locked->status->value,
                'event' => DocumentHistoryEvent::Assigned,
                'user_id' => $actor->id,
                'source' => StatusChangeSource::User,
                'comment' => $manager->name,
            ]);

            return $locked;
        });
    }

    public function markLost(Lead $lead, User $actor, string $reason): Lead
    {
        $this->authorize($lead, $actor);

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('crm.confirm.reason_required')]);
        }

        return DB::transaction(function () use ($lead, $actor, $reason): Lead {
            $locked = $this->lockOpen($lead);

            return $this->close($locked, $actor, LeadStatus::Lost, mb_substr(trim($reason), 0, 1000));
        });
    }

    /**
     * @param  array{legal_name: string, tax_id?: ?string}  $input
     */
    public function createCompany(Lead $lead, User $actor, array $input): Company
    {
        $this->authorize($lead, $actor);
        $this->refuseWhileRegistrationPending($lead);

        $taxId = filled($input['tax_id'] ?? null) ? trim((string) $input['tax_id']) : null;

        if ($taxId !== null && Company::where('tax_id', $taxId)->exists()) {
            throw ValidationException::withMessages(['taxId' => __('leads.errors.stir_exists')]);
        }

        return DB::transaction(function () use ($lead, $actor, $input, $taxId): Company {
            $locked = $this->lockOpen($lead);

            $company = Company::create([
                'legal_name' => trim($input['legal_name']),
                'tax_id' => $taxId,
                'is_client' => true,
                'is_supplier' => false,
                'status' => CompanyStatus::Active,
                'registration_status' => RegistrationStatus::Approved,
                'manager_id' => $locked->manager_id ?? $actor->id,
                'price_type_id' => DefaultPriceType::forNewClient()?->id,
                'phone' => $locked->telegramAccount?->phone ?? $locked->contact_phone,
                'email' => $locked->contact_email,
            ]);

            $this->attachContact($locked, $company);
            $this->convert($locked, $actor, $company);

            return $company;
        });
    }

    public function linkCompany(Lead $lead, User $actor, Company $company): Company
    {
        $this->authorize($lead, $actor);
        $this->refuseWhileRegistrationPending($lead);

        if (! $company->isRegistrationApproved() || $company->trashed()) {
            throw ValidationException::withMessages(['companyId' => __('leads.errors.company_not_approved')]);
        }

        return DB::transaction(function () use ($lead, $actor, $company): Company {
            $locked = $this->lockOpen($lead);
            $this->attachContact($locked, $company);
            $this->convert($locked, $actor, $company);

            return $company;
        });
    }

    public function pendingRegistrationExists(Lead $lead): bool
    {
        return $lead->pendingRegistration() !== null;
    }

    private function authorize(Lead $lead, User $actor): void
    {
        if (! $actor->can('leads.manage') || ! $lead->isVisibleTo($actor)) {
            throw new AuthorizationException;
        }
    }

    private function refuseWhileRegistrationPending(Lead $lead): void
    {
        if ($this->pendingRegistrationExists($lead)) {
            throw ValidationException::withMessages(['lead' => __('leads.errors.registration_pending')]);
        }
    }

    private function lockOpen(Lead $lead): Lead
    {
        $locked = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isOpen()) {
            throw ValidationException::withMessages(['lead' => __('leads.errors.closed', ['status' => $locked->status->label()])]);
        }

        return $locked;
    }

    private function convert(Lead $lead, User $actor, Company $company): void
    {
        $lead->forceFill(['company_id' => $company->id, 'company_name' => $lead->company_name ?? $company->legal_name])->save();
        $this->close($lead, $actor, LeadStatus::Converted, $company->legal_name);
    }

    private function close(Lead $lead, User $actor, LeadStatus $status, ?string $comment): Lead
    {
        $from = $lead->status;
        $lead->forceFill(['status' => $status, 'manager_id' => $lead->manager_id ?? $actor->id])->save();
        $lead->statusHistory()->create([
            'from_status' => $from->value,
            'to_status' => $status->value,
            'user_id' => $actor->id,
            'source' => StatusChangeSource::User,
            'comment' => $comment,
        ]);

        return $lead;
    }

    /**
     * The lead's Telegram person as an active contact of the company: their CRM user, or a new one (no email, a
     * random password, Telegram linked; the verified phone when nobody else has it). Their participant roles then
     * follow all their approved companies (ParticipantRoles; staff users are left alone).
     */
    private function attachContact(Lead $lead, Company $company): void
    {
        $account = $lead->telegramAccount;

        if ($account === null) {
            return;
        }

        $user = $account->user ?? User::where('telegram_chat_id', $account->telegram_user_id)->first() ?? $this->newContactUser($account);

        $link = CompanyUser::firstOrNew(['company_id' => $company->id, 'user_id' => $user->id]);
        $link->fill(['status' => ContactStatus::Active, 'contact_role' => $link->contact_role ?? ContactRole::Other, 'can_order' => $link->exists ? $link->can_order : true])->save();

        app(ParticipantRoles::class)->sync($user);

        if ($company->default_contact_user_id === null && $company->is_client) {
            $company->forceFill(['default_contact_user_id' => $user->id])->save();
        }

        if ($account->user_id !== $user->id) {
            $account->forceFill(['user_id' => $user->id])->save();
        }
    }

    private function newContactUser(TelegramAccount $account): User
    {
        $phone = $account->phone !== null && ! User::where('phone', $account->phone)->exists() ? $account->phone : null;

        $user = new User;
        $user->forceFill([
            'name' => mb_substr($account->displayName(), 0, 255),
            'email' => null,
            'password' => Hash::make(Str::password(40)),
            'phone' => $phone,
            'phone_verified_at' => $phone !== null ? $account->phone_verified_at : null,
            'telegram_chat_id' => $account->telegram_user_id,
            'telegram_username' => $account->username,
            'telegram_linked_at' => now(),
            'locale' => TelegramLocale::fromLanguageCode($account->language_code),
        ])->save();

        return $user;
    }
}
