<?php

namespace App\Services\Registrations;

use App\Enums\CompanyType;
use App\Enums\ContactStatus;
use App\Enums\LeadStatus;
use App\Enums\RegistrationRejectReason;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyRegistrationReviewed;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Contacts\ParticipantRoles;
use App\Services\Pricing\DefaultPriceType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approve or reject a registration (user, 2026-10-21; admin and sales-manager, registrations.approve): a Telegram
 * Mini App form or, since S4, a storefront request by an unknown visitor (source website).
 *
 * Approve: a pending company becomes approved with the chosen manager (the approver by default); a company the
 * person joined keeps its manager (or gets this one if it had none). The contact link becomes active and the
 * person gets the participant roles of the company's types (buyer → customer, supplier → supplier; transport/other
 * have none yet). The person's lead (the website lead, else their Telegram lead) is marked converted. The person is
 * told in Telegram, in their language, with the Mini App button, when they have Telegram. A website request needs a
 * STIR first (setStir()); the company's website drafts then get its manager and go to 1C (WebsiteDrafts).
 *
 * Reject: a company created by this registration is marked rejected (its website drafts are soft-deleted), the
 * pending contact link is removed, a website lead is marked lost, and the person gets a polite message when they have
 * Telegram. They may submit again.
 *
 * mergeInto(): "Belongs to existing company…" for a website request that is really an existing client.
 */
class RegistrationReview
{
    /**
     * $priceTypeId: for a new buyer company (user, 2026-10-23), default the "Client" price type; a company that was
     * already approved (a join) keeps its own. $addTypes: on a join, requested types the company doesn't have yet that
     * the approver ticked ("Also add type"); anything else in it is ignored. $stirChecked: "I checked that this company
     * exists", required (and recorded: who, when) whenever the STIR isn't a registry match.
     *
     * @param  list<string>  $addTypes
     *
     * @throws AuthorizationException|ValidationException
     */
    public function approve(CompanyRegistration $registration, User $reviewer, ?int $managerId = null, ?int $priceTypeId = null, array $addTypes = [], bool $stirChecked = false): CompanyRegistration
    {
        $this->authorize($reviewer);

        if ($priceTypeId !== null && ! PriceType::whereKey($priceTypeId)->exists()) {
            throw ValidationException::withMessages(['priceTypeId' => __('crm.registrations.errors.price_type')]);
        }

        // Only an admin gives Dealer / Integrator prices (S8 decision 2); everyone else approves with Client.
        if ($priceTypeId !== null && ! DefaultPriceType::mayAssign($reviewer, $priceTypeId)) {
            throw ValidationException::withMessages(['priceTypeId' => __('companies.terms.errors.price_type_admin_only')]);
        }

        $manager = $managerId === null || $managerId === $reviewer->id ? $reviewer : User::find($managerId);

        if ($manager === null || ! $manager->hasAnyRole(['admin', 'sales-manager'])) {
            throw ValidationException::withMessages(['managerId' => __('crm.registrations.errors.manager')]);
        }

        DB::transaction(function () use ($registration, $reviewer, $manager, $priceTypeId, $addTypes, $stirChecked): void {
            $locked = $this->lockPending($registration);

            // A website company reaches 1C and later invoices only with a STIR (S4 follow-ups): staff enter it first.
            if (blank($locked->tax_id)) {
                throw ValidationException::withMessages(['stir' => __('website.crm.errors.stir_required')]);
            }

            if (StirCheck::statusOf($locked) !== StirCheck::FOUND) {
                if (! $stirChecked) {
                    throw ValidationException::withMessages(['stirChecked' => __('crm.registrations.errors.stir_unverified')]);
                }

                $locked->forceFill(['stir_confirmed_by' => $reviewer->id, 'stir_confirmed_at' => now()]);
            }

            $company = Company::whereKey($locked->company_id)->lockForUpdate()->first();
            $user = $locked->user;

            if ($company === null) {
                throw ValidationException::withMessages(['registration' => __('crm.registrations.errors.company_gone')]);
            }

            if ($user?->isStaff()) {
                throw ValidationException::withMessages(['registration' => __('crm.registrations.errors.staff')]);
            }

            if (! $company->isRegistrationApproved()) {
                $company->forceFill([
                    'registration_status' => RegistrationStatus::Approved,
                    'registration_reviewed_by' => $reviewer->id,
                    'registration_reviewed_at' => now(),
                    'manager_id' => $manager->id,
                    'tax_id' => $company->tax_id ?? $locked->tax_id,
                ]);

                if ($company->is_client && $company->price_type_id === null) {
                    $company->price_type_id = $priceTypeId ?? DefaultPriceType::forNewClient()?->id;
                }

                $company->save();
                app(WebsiteDrafts::class)->onCompanyApproved($company, $reviewer);
            } else {
                if ($company->manager_id === null) {
                    $company->manager_id = $manager->id;
                }

                foreach (self::addableTypes($locked, $company) as $type) {
                    if (in_array($type->value, $addTypes, true)) {
                        $company->setAttribute($type->column(), true);
                    }
                }

                $company->save();
            }

            // No user: a website request whose phone belongs to staff (never attached, S4).
            if ($user !== null) {
                $link = CompanyUser::firstOrNew(['company_id' => $company->id, 'user_id' => $user->id]);
                $link->fill(['status' => ContactStatus::Active, 'can_order' => $link->exists ? $link->can_order : true])->save();

                // Participant roles follow the types of all the person's approved companies (ParticipantRoles).
                app(ParticipantRoles::class)->sync($user->refresh());

                if ($company->default_contact_user_id === null && $company->is_client) {
                    $company->forceFill(['default_contact_user_id' => $user->id])->save();
                }
            }

            $this->close($locked, RegistrationStatus::Approved, $reviewer);
            $this->convertLead($locked, $company, $reviewer);
        });

        $this->notify($registration);

        return $registration->refresh();
    }

    /**
     * $reason is the message the person gets (as written); with a reason code (the Reject dialog) it is required,
     * except when the person can't be told (a website contact without Telegram: staff call them).
     *
     * @throws AuthorizationException|ValidationException
     */
    public function reject(CompanyRegistration $registration, User $reviewer, ?string $reason = null, ?RegistrationRejectReason $code = null): CompanyRegistration
    {
        $this->authorize($reviewer);

        if ($code !== null && blank($reason) && self::canNotify($registration)) {
            throw ValidationException::withMessages(['reason' => __('crm.registrations.errors.message_required')]);
        }

        DB::transaction(function () use ($registration, $reviewer, $reason, $code): void {
            $locked = $this->lockPending($registration);
            $company = $locked->company_id !== null ? Company::whereKey($locked->company_id)->lockForUpdate()->first() : null;

            if ($company !== null && ! $locked->joined_existing_company && $company->registration_status === RegistrationStatus::Pending) {
                $company->forceFill([
                    'registration_status' => RegistrationStatus::Rejected,
                    'registration_reviewed_by' => $reviewer->id,
                    'registration_reviewed_at' => now(),
                ])->save();

                app(WebsiteDrafts::class)->onCompanyRejected($company, $reviewer);
            }

            // Model deletes, so a remaining link is promoted to primary (CompanyUser::deleted).
            CompanyUser::where('company_id', $locked->company_id)
                ->where('user_id', $locked->user_id)
                ->where('status', ContactStatus::Pending)
                ->get()
                ->each->delete();

            $locked->rejection_reason = filled($reason) ? trim($reason) : null;
            $locked->rejection_reason_code = $code;
            $this->close($locked, RegistrationStatus::Rejected, $reviewer);
            $this->loseLead($locked, $reviewer, $code?->label(config('crm.default_locale')) ?? $locked->rejection_reason ?? '—');
        });

        $this->notify($registration);

        return $registration->refresh();
    }

    /**
     * Enter or correct the STIR of a pending request (S4: a website request needs one before approval), then check
     * it again. A STIR that already belongs to an approved company is refused: use "Belongs to existing company…".
     *
     * @throws AuthorizationException|ValidationException
     */
    public function setStir(CompanyRegistration $registration, User $reviewer, string $stir): CompanyRegistration
    {
        $this->authorize($reviewer);
        $stir = (string) preg_replace('/\s+/', '', $stir);

        if (preg_match('/^(\d{9}|\d{14})$/', $stir) !== 1) {
            throw ValidationException::withMessages(['stir' => __('website.request.errors.stir')]);
        }

        $owner = Company::where('tax_id', $stir)->where('registration_status', RegistrationStatus::Approved)->orderBy('id')->first();

        if ($owner !== null) {
            throw ValidationException::withMessages(['stir' => __('website.crm.errors.stir_taken', ['company' => $owner->displayName()])]);
        }

        DB::transaction(function () use ($registration, $stir): void {
            $locked = $this->lockPending($registration);
            $locked->forceFill(['tax_id' => $stir])->save();

            $company = $locked->joined_existing_company ? null : Company::whereKey($locked->company_id)->lockForUpdate()->first();

            if ($company !== null && ! $company->isRegistrationApproved()) {
                $company->forceFill(['tax_id' => $stir])->save();
            }
        });

        return app(StirCheck::class)->recheck($registration->refresh());
    }

    /**
     * "Belongs to existing company…" (S4): the request is really an existing approved client. The website drafts and
     * the person move there (the person as an active contact: the reviewer has checked it; other people of the pending
     * company as pending contacts), the lead converts to that company, the registration closes as rejected
     * (duplicate) and the pending company is marked rejected and removed when nothing else refers to it.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function mergeInto(CompanyRegistration $registration, User $reviewer, int $targetCompanyId): Company
    {
        $this->authorize($reviewer);

        return DB::transaction(function () use ($registration, $reviewer, $targetCompanyId): Company {
            $locked = $this->lockPending($registration);
            $pending = Company::whereKey($locked->company_id)->lockForUpdate()->first();

            if ($pending === null || $locked->joined_existing_company || $pending->isRegistrationApproved()) {
                throw ValidationException::withMessages(['registration' => __('website.crm.errors.merge_not_new')]);
            }

            $target = Company::query()->activeClient()->whereKey($targetCompanyId)->lockForUpdate()->first();

            if ($target === null || $target->is($pending)) {
                throw ValidationException::withMessages(['companyId' => __('website.crm.errors.merge_target')]);
            }

            app(WebsiteDrafts::class)->moveTo($pending, $target, $reviewer);

            foreach (CompanyUser::where('company_id', $pending->id)->get() as $link) {
                $isPerson = $link->user_id === $locked->user_id;
                $existing = CompanyUser::where('company_id', $target->id)->where('user_id', $link->user_id)->first();

                if ($existing === null) {
                    CompanyUser::create([
                        'company_id' => $target->id,
                        'user_id' => $link->user_id,
                        'contact_role' => $link->contact_role,
                        'status' => $isPerson ? ContactStatus::Active : ContactStatus::Pending,
                        'can_order' => true,
                    ]);
                } elseif ($isPerson && $existing->status !== ContactStatus::Active) {
                    $existing->update(['status' => ContactStatus::Active]);
                }

                $link->delete();
            }

            if ($locked->user !== null) {
                app(ParticipantRoles::class)->sync($locked->user->refresh());
            }

            $pending->forceFill([
                'registration_status' => RegistrationStatus::Rejected,
                'registration_reviewed_by' => $reviewer->id,
                'registration_reviewed_at' => now(),
            ])->save();

            $locked->rejection_reason_code = RegistrationRejectReason::Duplicate;
            $locked->rejection_reason = __('website.crm.merged_into', ['company' => $target->legal_name], config('crm.default_locale'));
            $this->close($locked, RegistrationStatus::Rejected, $reviewer);
            $this->convertLead($locked, $target, $reviewer);

            if (! $pending->offers()->withTrashed()->exists() && ! $pending->orders()->exists() && ! $pending->registrations()->pending()->exists()) {
                $pending->delete();
            }

            return $target;
        });
    }

    /**
     * Whether the person can be told the outcome (Telegram linked). Website contacts usually can't: staff call them.
     */
    public static function canNotify(CompanyRegistration $registration): bool
    {
        return (bool) $registration->user?->hasTelegram();
    }

    /**
     * Types the person asked for that an already approved company doesn't have (the "Also add type" ticks).
     *
     * @return list<CompanyType>
     */
    public static function addableTypes(CompanyRegistration $registration, ?Company $company): array
    {
        if ($company === null || ! $company->isRegistrationApproved()) {
            return [];
        }

        return array_values(array_filter($registration->types(), fn (CompanyType $type): bool => ! $company->getAttribute($type->column())));
    }

    /**
     * The person's notice; the job itself sends nothing to someone without Telegram (most website contacts).
     */
    private function notify(CompanyRegistration $registration): void
    {
        NotifyRegistrationReviewed::dispatch($registration->id);
    }

    private function authorize(User $reviewer): void
    {
        if (! $reviewer->can('registrations.approve')) {
            throw new AuthorizationException;
        }
    }

    private function lockPending(CompanyRegistration $registration): CompanyRegistration
    {
        $locked = CompanyRegistration::whereKey($registration->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isPending()) {
            throw ValidationException::withMessages(['registration' => __('crm.registrations.errors.already_reviewed')]);
        }

        return $locked;
    }

    private function close(CompanyRegistration $registration, RegistrationStatus $status, User $reviewer): void
    {
        $registration->forceFill(['status' => $status, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();

        $registration->statusHistory()->create([
            'from_status' => RegistrationStatus::Pending->value,
            'to_status' => $status->value,
            'user_id' => $reviewer->id,
            'source' => StatusChangeSource::User,
            'comment' => $registration->rejection_reason,
        ]);
    }

    /**
     * A rejected website request: its lead is lost, with the reason (S4 follow-ups).
     */
    private function loseLead(CompanyRegistration $registration, User $reviewer, string $reason): void
    {
        $lead = $registration->lead;

        if ($lead === null || ! $lead->isOpen()) {
            return;
        }

        $from = $lead->status;
        $lead->forceFill(['status' => LeadStatus::Lost])->save();
        $lead->statusHistory()->create([
            'from_status' => $from->value,
            'to_status' => LeadStatus::Lost->value,
            'user_id' => $reviewer->id,
            'source' => StatusChangeSource::User,
            'comment' => $reason,
        ]);
    }

    private function convertLead(CompanyRegistration $registration, Company $company, User $reviewer): void
    {
        $lead = $registration->personLead();

        if ($lead === null || in_array($lead->status, [LeadStatus::Converted, LeadStatus::Lost], true)) {
            return;
        }

        $from = $lead->status;
        $lead->forceFill(['status' => LeadStatus::Converted, 'company_id' => $company->id, 'company_name' => $lead->company_name ?? $company->legal_name])->save();
        $lead->statusHistory()->create([
            'from_status' => $from->value,
            'to_status' => LeadStatus::Converted->value,
            'user_id' => $reviewer->id,
            'source' => StatusChangeSource::User,
            // The company name, as LeadWorkflow writes it (the conversation timeline shows "Lead converted: …").
            'comment' => $company->legal_name,
        ]);
    }
}
