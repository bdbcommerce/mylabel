<?php

namespace App\Services\Registrations;

use App\Enums\CompanyStatus;
use App\Enums\CompanyType;
use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\MiniApp\MiniAppAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mini App registration form → company + pending contact (user, 2026-10-21).
 *
 * - New STIR: the company is created right away with registration_status pending and the picked type flags
 *   (buyer = is_client, supplier, transport, other); the person is attached as a pending contact.
 * - STIR already known: the person joins that company as a pending contact; no duplicate company. A company whose
 *   registration was rejected is re-opened as pending with the new types.
 * - The name comes from the STIR lookup when configured, else the form, else "Company (STIR …)".
 *
 * Admin/sales-manager then approve or reject it (RegistrationReview).
 */
class RegistrationSubmitter
{
    public function __construct(private StirCheck $stirCheck, private MiniAppAccess $access) {}

    /**
     * @param  array{full_name: string, stir: string, company_types: list<string>, company_name?: ?string, wants_dealer_prices?: bool}  $input  validated
     *
     * @throws ValidationException when the person may not submit now
     */
    public function submit(User $user, ?TelegramAccount $account, array $input): CompanyRegistration
    {
        $state = $this->access->stateFor($user);

        // An approved contact may register one more company, but never while another request is under review.
        if ($state === MiniAppAccess::STATE_APPROVED && $user->companyRegistrations()->pending()->exists()) {
            $state = MiniAppAccess::STATE_PENDING;
        }

        if (! in_array($state, [MiniAppAccess::STATE_FORM, MiniAppAccess::STATE_REJECTED, MiniAppAccess::STATE_APPROVED], true)) {
            throw ValidationException::withMessages(['registration' => __("telegram.mini_app.cannot_submit.{$state}")]);
        }

        $stir = $input['stir'];
        $types = array_values(array_unique($input['company_types']));
        $check = $this->stirCheck->check($stir);
        $lookup = $check['result'];

        $registration = DB::transaction(function () use ($user, $account, $input, $stir, $types, $lookup, $check): CompanyRegistration {
            $company = Company::query()
                ->where('tax_id', $stir)
                ->orderByRaw("case registration_status when 'approved' then 0 when 'pending' then 1 else 2 end")
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            $existingLink = $company !== null
                ? CompanyUser::where('company_id', $company->id)->where('user_id', $user->id)->first()
                : null;

            if ($existingLink?->status === ContactStatus::Active && $company->isRegistrationApproved()) {
                throw ValidationException::withMessages(['stir' => __('telegram.mini_app.already_member')]);
            }

            $companyName = $lookup?->legalName ?? (filled($input['company_name'] ?? null) ? trim((string) $input['company_name']) : null);
            $joinsExisting = $company !== null && $company->registration_status !== RegistrationStatus::Rejected;

            if ($company === null) {
                $company = new Company([
                    'legal_name' => $companyName ?? __('telegram.registration.unnamed_company', ['stir' => $stir], config('crm.default_locale')),
                    'tax_id' => $stir,
                    'status' => CompanyStatus::Active,
                    'phone' => $user->phone,
                ]);
            }

            if (! $joinsExisting) {
                $company->fill(array_merge($this->flagsFor($types), [
                    'registration_status' => RegistrationStatus::Pending,
                    'registration_reviewed_by' => null,
                    'registration_reviewed_at' => null,
                ]));

                if ($companyName !== null) {
                    $company->legal_name = $companyName;
                }

                $company->save();
            }

            if ($existingLink === null) {
                CompanyUser::create([
                    'company_id' => $company->id,
                    'user_id' => $user->id,
                    'contact_role' => ContactRole::Other,
                    'status' => ContactStatus::Pending,
                    'can_order' => true,
                ]);
            } elseif ($existingLink->status !== ContactStatus::Pending) {
                $existingLink->update(['status' => ContactStatus::Pending]);
            }

            $user->forceFill(['name' => trim($input['full_name'])])->save();

            $registration = CompanyRegistration::create([
                'user_id' => $user->id,
                'telegram_account_id' => $account?->id,
                'company_id' => $company->id,
                'full_name' => trim($input['full_name']),
                'tax_id' => $stir,
                'company_name' => $companyName,
                'company_types' => $types,
                'joined_existing_company' => $joinsExisting,
                'wants_dealer_prices' => (bool) ($input['wants_dealer_prices'] ?? false),
                'stir_lookup' => StirCheck::toStored($check),
                'status' => RegistrationStatus::Pending,
            ]);

            $registration->statusHistory()->create([
                'to_status' => RegistrationStatus::Pending->value,
                'source' => StatusChangeSource::Telegram,
                'user_id' => $user->id,
            ]);

            return $registration;
        });

        return $registration->load('company');
    }

    /**
     * @param  list<string>  $types
     * @return array<string, bool>
     */
    private function flagsFor(array $types): array
    {
        return collect(CompanyType::general())
            ->mapWithKeys(fn (CompanyType $type): array => [$type->column() => in_array($type->value, $types, true)])
            ->all();
    }
}
