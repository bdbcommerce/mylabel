<?php

namespace App\Services\Companies;

use App\Models\Company;
use App\Models\CompanyBankAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Company bank accounts (S8 decision 10 + Q3/Q4): admin and finance edit them for every company, every add / change /
 * remove / default switch is written to the company's history (account shown masked there, ••••6001); full numbers
 * only for admin, finance and purchase manager. Exactly one default account when there is any.
 * A domestic account: MFO 5 digits + 20-digit number; a foreign company's: SWIFT (8 or 11) + IBAN / account (up to 34).
 */
class BankAccounts
{
    public const CURRENCIES = ['UZS', 'USD', 'EUR', 'RUB'];

    public function __construct(private CompanyHistory $history) {}

    /**
     * "••••6001".
     */
    public static function mask(?string $number): string
    {
        $number = (string) $number;

        return $number === '' ? '—' : '••••'.substr($number, -4);
    }

    /**
     * Grouped by 4 for reading: "2020 8000 9051 2345 6001".
     */
    public static function grouped(?string $number): string
    {
        return trim(chunk_split((string) $number, 4, ' '));
    }

    public static function describe(CompanyBankAccount $account): string
    {
        return $account->bank_name.' '.self::mask($account->account_number).' '.$account->currency;
    }

    /**
     * @param  array{bank_name: string, mfo?: ?string, swift?: ?string, account_number: string, currency: string, is_default?: bool}  $data
     *
     * @throws ValidationException
     */
    public function save(Company $company, User $actor, ?int $accountId, array $data): CompanyBankAccount
    {
        Gate::forUser($actor)->authorize('manageBankAccounts', $company);
        $values = $this->validated($company, $data);

        return DB::transaction(function () use ($company, $actor, $accountId, $values): CompanyBankAccount {
            $account = $accountId === null ? new CompanyBankAccount(['company_id' => $company->id]) : $company->bankAccounts()->findOrFail($accountId);
            $old = $account->exists ? self::describe($account) : null;
            $isFirst = ! $company->bankAccounts()->exists();

            $account->fill($values + ['is_default' => $values['is_default'] || $isFirst]);

            // D5 (S11): who last added or changed the details themselves (a default switch alone doesn't count).
            if (! $account->exists || $account->isDirty(['bank_name', 'mfo', 'swift', 'account_number', 'currency'])) {
                $account->forceFill(['changed_by' => $actor->id, 'changed_at' => now()]);
            }

            $account->save();

            if ($account->is_default) {
                $company->bankAccounts()->whereKeyNot($account->id)->update(['is_default' => false]);
            } elseif (! $company->bankAccounts()->where('is_default', true)->exists()) {
                $account->forceFill(['is_default' => true])->save();
            }

            $this->history->fieldChanged($company, 'bank_account', $old, self::describe($account).($account->is_default ? ' ✓' : ''), $actor);

            return $account;
        });
    }

    public function remove(Company $company, User $actor, int $accountId): void
    {
        Gate::forUser($actor)->authorize('manageBankAccounts', $company);

        DB::transaction(function () use ($company, $actor, $accountId): void {
            $account = $company->bankAccounts()->findOrFail($accountId);
            $wasDefault = $account->is_default;
            $old = self::describe($account);
            $account->delete();

            if ($wasDefault) {
                $company->bankAccounts()->orderBy('id')->first()?->forceFill(['is_default' => true])->save();
            }

            $this->history->fieldChanged($company, 'bank_account', $old, null, $actor);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{bank_name: string, mfo: ?string, swift: ?string, account_number: string, currency: string, is_default: bool}
     *
     * @throws ValidationException
     */
    private function validated(Company $company, array $data): array
    {
        $errors = [];
        $bank = trim((string) ($data['bank_name'] ?? ''));
        $currency = strtoupper((string) ($data['currency'] ?? 'UZS'));
        $mfo = preg_replace('/\D+/', '', (string) ($data['mfo'] ?? ''));
        $swift = strtoupper(preg_replace('/\s+/', '', (string) ($data['swift'] ?? '')));
        $number = $company->is_foreign
            ? strtoupper((string) preg_replace('/\s+/', '', (string) ($data['account_number'] ?? '')))
            : (string) preg_replace('/\D+/', '', (string) ($data['account_number'] ?? ''));

        if ($bank === '' || mb_strlen($bank) > 255) {
            $errors['bank.bank_name'] = __('companies.bank.errors.bank_name');
        }

        if (! in_array($currency, self::CURRENCIES, true)) {
            $errors['bank.currency'] = __('companies.bank.errors.currency');
        }

        if ($company->is_foreign) {
            if (preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $swift) !== 1) {
                $errors['bank.swift'] = __('companies.bank.errors.swift');
            }

            if (preg_match('/^[A-Z0-9]{8,34}$/', $number) !== 1) {
                $errors['bank.account_number'] = __('companies.bank.errors.iban');
            }
        } else {
            if (preg_match('/^\d{5}$/', $mfo) !== 1) {
                $errors['bank.mfo'] = __('companies.bank.errors.mfo');
            }

            if (preg_match('/^\d{20}$/', $number) !== 1) {
                $errors['bank.account_number'] = __('companies.bank.errors.account_number');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'bank_name' => $bank,
            'mfo' => $company->is_foreign ? null : $mfo,
            'swift' => $company->is_foreign ? $swift : null,
            'account_number' => $number,
            'currency' => $currency,
            'is_default' => (bool) ($data['is_default'] ?? false),
        ];
    }
}
