<?php

namespace App\Services\Documents;

use App\Enums\ContractType;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\SalesContract;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Issues sales contracts (user, 2026-10-21). A contract is assigned when an order is created, directly or from an
 * offer: an annual client's first order of the calendar year (Tashkent) creates that year's contract and later
 * orders of that year reuse it; a per-order client gets a new contract with every order. Numbers are global across
 * clients and restart at 1 every 1 January (DocumentSequence 'sales_contract', one row per year, edited in
 * Settings → Contracts); a number is formatted once, when issued, and never reused.
 */
class SalesContracts
{
    public const SEQUENCE = 'sales_contract';

    /**
     * The contract for a new order of $company, issued now if needed. Runs inside the order's transaction: the
     * company row is locked so two first orders of an annual client can't both create the year's contract, and a
     * rolled-back order takes its contract number back with it. $fallback is used when the card has no contract
     * type (an order from an offer can't ask); without one that is refused.
     *
     * @return array{contract: SalesContract, issued: bool}
     */
    public function assign(Company $company, ?User $actor, ?CarbonInterface $date = null, ?ContractType $fallback = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A sales contract is assigned only inside the order-creation transaction.');
        }

        $locked = Company::withTrashed()->whereKey($company->id)->lockForUpdate()->firstOrFail();
        $type = $locked->contract_type ?? $fallback;

        if (! $type instanceof ContractType) {
            throw new TransitionNotAllowed(__('orders.errors.contract_type_missing'));
        }

        $date = ($date ?? today())->copy()->startOfDay();

        if ($type === ContractType::Annual && ($existing = $this->annualContract($locked, $date->year)) !== null) {
            return ['contract' => $existing, 'issued' => false];
        }

        $seq = DocumentSequence::nextValue(self::SEQUENCE, $date);

        $contract = SalesContract::create([
            'company_id' => $locked->id,
            'type' => $type,
            'year' => $date->year,
            'seq' => $seq,
            'number' => ContractNumberFormat::format(ContractNumberFormat::current(), $seq, $date->year),
            'contract_date' => $date->toDateString(),
            'created_by' => $actor?->id,
        ]);

        return ['contract' => $contract, 'issued' => true];
    }

    public function annualContract(Company $company, int $year): ?SalesContract
    {
        return SalesContract::query()
            ->where('company_id', $company->id)
            ->where('type', ContractType::Annual)
            ->where('year', $year)
            ->orderBy('seq')
            ->first();
    }

    /**
     * What Continue would do for $company today (step 1 preview, a hint only: the number is fixed on Continue).
     *
     * @return array{type: ?ContractType, existing: ?SalesContract, next: string}
     */
    public function preview(Company $company, ?ContractType $type = null): array
    {
        $type ??= $company->contract_type;
        $year = today()->year;

        return [
            'type' => $type,
            'existing' => $type === ContractType::Annual ? $this->annualContract($company, $year) : null,
            'next' => ContractNumberFormat::format(ContractNumberFormat::current(), $this->nextNumber($year), $year),
        ];
    }

    /**
     * The next free number of $year (not reserved: a preview).
     */
    public function nextNumber(int $year): int
    {
        return (int) DocumentSequence::query()->where('document_type', self::SEQUENCE)->where('period', $year)->value('last_number') + 1;
    }

    /**
     * The highest number issued in $year (0 = none).
     */
    public function lastIssuedSeq(int $year): int
    {
        return (int) SalesContract::query()->where('year', $year)->max('seq');
    }

    /**
     * Settings → Contracts: continue $year's numbering from $next (e.g. after paper contracts). Only the current and
     * next year; never at or below a number already issued. Checked again under the counter's row lock.
     */
    public function setNextNumber(int $year, int $next): void
    {
        $currentYear = today()->year;

        if (! in_array($year, [$currentYear, $currentYear + 1], true)) {
            throw new TransitionNotAllowed(__('orders.settings.counter_errors.read_only'));
        }

        DB::transaction(function () use ($year, $next): void {
            DocumentSequence::ensurePeriod(self::SEQUENCE, $year);
            $sequence = DocumentSequence::query()->where('document_type', self::SEQUENCE)->where('period', $year)->lockForUpdate()->firstOrFail();
            $lastIssued = $this->lastIssuedSeq($year);

            if ($next <= $lastIssued || $next < 1) {
                $last = SalesContract::query()->where('year', $year)->where('seq', $lastIssued)->value('number');

                throw new TransitionNotAllowed($lastIssued === 0
                    ? __('orders.settings.counter_errors.min_one')
                    : __('orders.settings.counter_errors.too_low', ['min' => $lastIssued + 1, 'number' => $last]));
            }

            $sequence->update(['last_number' => $next - 1]);
        });
    }
}
