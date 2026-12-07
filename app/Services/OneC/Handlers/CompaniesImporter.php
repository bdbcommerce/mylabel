<?php

namespace App\Services\OneC\Handlers;

use App\Enums\AddressType;
use App\Enums\ContractType;
use App\Enums\DocumentHistoryEvent;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\PriceType;
use App\Models\User;
use App\Services\Companies\CompanyHistory;
use App\Services\OneC\CompanyConflicts;
use App\Services\OneC\GoodsReceiptExpenseSync;
use App\Services\OneC\OfferSync;
use App\Services\OneC\PurchaseOrderSync;
use App\Services\OneC\SyncResult;
use Illuminate\Support\Facades\Log;

/**
 * Companies from 1C (S16 method 2, user 2026-12-06: GET crm/company, every company in one reply as { count, data[] }
 * with id, code, name, fullName, one_time, stir, mob, address).
 *
 *  - Matching: by external_1c_id, else by STIR. A STIR held by one CRM company without a 1C id links it (history
 *    "linked to 1C"; the POs, receipt expenses and website offers waiting for its 1C id go now). Several CRM companies
 *    with that STIR, one already linked to another 1C company, or one not approved (pending / rejected registration,
 *    never approved silently) = the record is skipped with a warning. No STIR = matched by the 1C id only.
 *  - New companies: approved, a buyer (is_client), no manager, no price type, no contacts, active.
 *  - Buyer mark (user 2026-12-07): is_client is set on a company the import creates and on a matched company that has
 *    no type at all. A company the CRM already knows as supplier / transport / other / investor keeps its types: the
 *    import never adds Buyer to it (staff tick it on the card). Nothing is ever switched off; a 1C supplier mark, if it
 *    is ever sent, only switches is_supplier on.
 *  - STIR conflicts (several CRM companies, linked elsewhere, not approved) are kept for the Customers list filter
 *    ?one_c_conflict=1 and, when they change, told once to finance + admins on Telegram (CompanyConflicts).
 *  - Names as 1C sends them (stars included), only outer spaces trimmed: short_name ← name, legal_name ← fullName.
 *  - tax_id ← stir (9 or 14 digits; empty = none; anything else is stored as none and warned), only while the CRM
 *    company has none (a STIR never changes after creation). phone ← mob, normalised to 998… when it is an Uzbek
 *    number, else stored as sent and warned. address ← the company's legal address, only when it has none.
 *  - contract_type ← one_time (true = per order, false = annual), only while the CRM company has none.
 *  - Never written: manager, price type (filled only when empty, from price_type_external_id), credit limit, terms,
 *    block, bank accounts, investor flag, contacts, notes. A company archived in the CRM is never restored (its
 *    details are updated, the history says so). A company missing from a later list is left alone.
 *  - The run preloads the companies by 1C id and STIR (no lookup per record); each record has its own savepoint.
 */
class CompaniesImporter extends InboundImporter
{
    /**
     * Company columns the 1C company sync may write.
     *
     * @var list<string>
     */
    public const ONE_C_OWNED_COLUMNS = ['external_1c_id', 'legal_name', 'short_name', 'tax_id', 'vat_code', 'is_client', 'is_supplier', 'phone', 'email'];

    /** @var array<string, Company> 1C id => company */
    private array $byExternal = [];

    /** @var array<string, list<Company>> STIR => companies */
    private array $byStir = [];

    /** @var array<int, true> company ids that already have a legal address */
    private array $withLegalAddress = [];

    /** @var array<string, int> warning code => records */
    private array $warnings = [];

    /** @var array<string, array<string, list<int>>> conflict kind => 1C id => CRM company ids */
    private array $conflicts = [];

    /** @var list<int> companies linked to their 1C id by STIR this run */
    private array $linked = [];

    protected function fieldNames(): array
    {
        return [...self::ONE_C_OWNED_COLUMNS, 'price_type_external_id', 'address', 'one_time', 'code'];
    }

    /**
     * A field missing under its configured 1C name is also read under the CRM name (older replies and tests).
     */
    protected function map(array $raw, array $fields): array
    {
        $record = parent::map($raw, $fields);

        foreach ($this->fieldNames() as $field) {
            if (! array_key_exists($field, $record) && array_key_exists($field, $raw)) {
                $record[$field] = is_string($raw[$field]) ? trim($raw[$field]) : $raw[$field];
            }
        }

        return $record;
    }

    public function run(array $endpoint, ?string $cursor, ?string $subjectId = null): SyncResult
    {
        $this->warnings = [];
        $this->linked = [];
        $this->conflicts = [];
        $result = parent::run($endpoint, $cursor, $subjectId);

        // The Customers filter and the one-per-change Telegram notice to finance + admins (user 2026-12-07).
        app(CompanyConflicts::class)->record($this->conflicts);

        foreach ($this->warnings as $code => $count) {
            $result->warn("companies.{$code}", ['count' => $count]);
        }

        // Products naming these companies as their 1C main supplier are linked now (one statement).
        ProductsImporter::resolveMainSuppliers();

        // Documents waiting for a company that just got its 1C id go now (after the import has committed).
        foreach ($this->linked as $companyId) {
            app(PurchaseOrderSync::class)->companyReady($companyId);
            app(GoodsReceiptExpenseSync::class)->companyReady($companyId);
            app(OfferSync::class)->companyReady($companyId);
        }

        return $result;
    }

    protected function fetchAll(array $endpoint, ?string $cursor): array
    {
        $raw = parent::fetchAll($endpoint, $cursor);
        $records = collect($raw)->map(fn (mixed $item): array => $this->map(is_array($item) ? $item : [], $endpoint['fields'] ?? []));
        $ids = $records->pluck('external_1c_id')->filter(fn (mixed $id): bool => filled($id))->map(fn (mixed $id): string => trim((string) $id))->unique()->values();
        $stirs = $records->pluck('tax_id')->map(fn (mixed $stir): ?string => self::stir($stir)[0])->filter()->unique()->values();

        $companies = Company::withTrashed()
            ->where(fn ($query) => $query->whereIn('external_1c_id', $ids->all())->orWhereIn('tax_id', $stirs->all()))
            ->orderBy('id')->get();

        $this->byExternal = [];
        $this->byStir = [];

        foreach ($companies as $company) {
            $this->remember($company);
        }

        $this->withLegalAddress = array_fill_keys(
            CompanyAddress::query()->whereIn('company_id', $companies->pluck('id'))->where('type', AddressType::Legal->value)->pluck('company_id')->all(),
            true,
        );

        return $raw;
    }

    protected function import(array $record): string
    {
        $externalId = trim($this->required($record, 'external_1c_id'));
        [$stir, $badStir] = self::stir($record['tax_id'] ?? null);

        if ($badStir) {
            $this->warning('bad_stir');
        }

        $company = $this->byExternal[$externalId] ?? null;
        $linksNow = false;

        if ($company === null && $stir !== null) {
            $candidates = $this->byStir[$stir] ?? [];

            if (count($candidates) > 1) {
                $this->conflict('duplicate_stir', $externalId, $candidates);

                return 'skipped_conflict';
            }

            if ($candidates !== []) {
                $candidate = $candidates[0];

                if (filled($candidate->external_1c_id)) {
                    $this->conflict('stir_linked_elsewhere', $externalId, [$candidate]);

                    return 'skipped_conflict';
                }

                if (! $candidate->isRegistrationApproved()) {
                    $this->conflict('not_approved', $externalId, [$candidate]);

                    return 'skipped_conflict';
                }

                $company = $candidate;
                $linksNow = true;
            }
        }

        $isNew = $company === null;
        $company ??= new Company(['registration_status' => RegistrationStatus::Approved, 'is_client' => true]);
        $history = app(CompanyHistory::class);

        $short = self::text($record['short_name'] ?? null);
        $legal = self::text($record['legal_name'] ?? null) ?? $short;

        if ($isNew && $legal === null) {
            $this->required([], 'legal_name');
        }

        $company->fill(array_filter([
            'external_1c_id' => $externalId,
            'legal_name' => $legal,
            'short_name' => $short,
            'vat_code' => self::text($record['vat_code'] ?? null),
            'email' => self::text($record['email'] ?? null),
            'phone' => $this->phone($record['phone'] ?? null),
        ], fn (mixed $value): bool => $value !== null));

        if ($stir !== null && blank($company->tax_id)) {
            $company->tax_id = $stir;
        }

        if (array_key_exists('one_time', $record) && $company->contract_type === null) {
            $company->contract_type = self::truthy($record['one_time']) ? ContractType::PerOrder : ContractType::Annual;
        }

        if (filled($record['price_type_external_id'] ?? null) && $company->price_type_id === null) {
            $company->price_type_id = PriceType::where('external_1c_id', $record['price_type_external_id'])->value('id');
        }

        // Buyer only for a company with no type yet (new ones are created as buyers); 1C marks only switch flags on.
        $switchedOn = [];
        $untyped = ! $company->is_client && ! $company->is_supplier && ! $company->is_transport && ! $company->is_other && ! $company->is_investor;

        foreach (['is_client' => $untyped, 'is_supplier' => self::truthy($record['is_supplier'] ?? false)] as $flag => $on) {
            if ($on && ! $company->getAttribute($flag)) {
                $company->setAttribute($flag, true);
                $switchedOn[] = $flag;
            }
        }

        $outcome = self::persist($company);
        $this->remember($company);
        $this->legalAddress($company, self::text($record['address'] ?? null));

        if ($isNew) {
            $history->created($company, null, source: StatusChangeSource::OneC);

            return 'created';
        }

        if ($linksNow) {
            $history->event($company, DocumentHistoryEvent::LinkedToOneC, null, meta: ['external_1c_id' => $externalId], source: StatusChangeSource::OneC);
            $this->linked[] = $company->id;
        }

        foreach ($switchedOn as $flag) {
            $history->fieldChanged($company, $flag, false, true, null, source: StatusChangeSource::OneC);
        }

        if ($company->trashed() && $outcome !== 'skipped') {
            $history->event($company, DocumentHistoryEvent::KeptArchivedFromOneC, null, source: StatusChangeSource::OneC);
            Log::info('1C sent a company archived in the CRM; it stays archived.', ['company_id' => $company->id, 'external_1c_id' => $externalId]);
        }

        return $linksNow ? 'linked' : $outcome;
    }

    /**
     * The company's legal address from 1C, only when it has none (staff edit addresses on the card).
     */
    private function legalAddress(Company $company, ?string $address): void
    {
        if ($address === null || isset($this->withLegalAddress[$company->id])) {
            return;
        }

        $company->addresses()->create([
            'type' => AddressType::Legal,
            'address' => $address,
            'is_default' => $company->wasRecentlyCreated || ! $company->addresses()->exists(),
        ]);
        $this->withLegalAddress[$company->id] = true;
    }

    /**
     * 998XXXXXXXXX for an Uzbek number (9 digits, or 12 starting 998); anything else as sent (warned); blank = null.
     */
    private function phone(mixed $value): ?string
    {
        $sent = self::text($value);

        if ($sent === null) {
            return null;
        }

        $digits = User::normalizePhone($sent);

        if (strlen($digits) === 9) {
            return '998'.$digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '998')) {
            return $digits;
        }

        $this->warning('bad_phone');

        return mb_substr($sent, 0, 20);
    }

    private function remember(Company $company): void
    {
        if (filled($company->external_1c_id)) {
            $this->byExternal[(string) $company->external_1c_id] = $company;
        }

        if (filled($company->tax_id)) {
            $list = $this->byStir[(string) $company->tax_id] ?? [];

            if (! in_array($company, $list, true)) {
                $list[] = $company;
            }

            $this->byStir[(string) $company->tax_id] = $list;
        }
    }

    /**
     * A STIR conflict: a run warning and the CRM companies involved (for the filter and the notice).
     *
     * @param  list<Company>  $companies
     */
    private function conflict(string $kind, string $externalId, array $companies): void
    {
        $this->warning($kind);
        $this->conflicts[$kind][$externalId] = array_map(fn (Company $company): int => $company->id, $companies);
    }

    private function warning(string $code): void
    {
        $this->warnings[$code] = ($this->warnings[$code] ?? 0) + 1;
    }

    /**
     * [the STIR (9 or 14 digits) or null, whether something unusable was sent].
     *
     * @return array{0: ?string, 1: bool}
     */
    private static function stir(mixed $value): array
    {
        $sent = self::text($value);

        if ($sent === null) {
            return [null, false];
        }

        $digits = preg_replace('/\D+/', '', $sent);

        return in_array(strlen((string) $digits), [9, 14], true) && preg_match('/^[\d\s]+$/', $sent) ? [$digits, false] : [null, true];
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    protected function recordKey(array $record): string
    {
        return (string) ($record['external_1c_id'] ?? $record['code'] ?? '?');
    }
}
