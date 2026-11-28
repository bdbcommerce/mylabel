<?php

namespace App\Services\Search;

use App\Enums\CompanyStatus;
use App\Enums\LeadStatus;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PriceAgreementStatus;
use App\Enums\ProductStatus;
use App\Enums\RegistrationStatus;
use App\Enums\TenderStatus;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PriceAgreement;
use App\Models\Product;
use App\Models\Tender;
use App\Models\User;
use App\Services\Leads\LeadQuery;
use App\Services\Settings\CompanyDetails;
use App\Services\Tenders\TenderView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * The CRM top-bar search (S9, spec .claude/crm/top-bar-search.html #spec). Six groups in a fixed order, each shown
 * only with its view permission and limited to exactly what its list shows the user (same visibility scope, same
 * list search scope over SearchTerm::variants()), so the box never reveals a record the user can't open:
 * - offers / orders: HasStaffVisibility (unassigned website drafts: only the roles that see every offer);
 * - companies: client side with customers.view, supplier-only with suppliers.view (as CompanyPolicy::view), archived,
 *   pending and rejected included;
 * - products (not deleted), price agreements (unscoped), leads (Lead::visibleTo: own + unassigned, admin all; name and
 *   phone only, never message text).
 *
 * One query per group (+ fixed eager loads), at most PER_GROUP + 1 rows each (the extra row only says "there is more",
 * no count queries). Rows: exact match (full number, contract / 1C number, STIR, SKU or barcode) first, then active
 * rows, then inactive ones, newest change first; a group with an exact match moves to the top.
 */
class CrmSearch
{
    public const PER_GROUP = 5;

    public const MAX_LENGTH = 100;

    public const THROTTLE_PER_MINUTE = 60;

    public const GROUPS = ['offers', 'orders', 'companies', 'products', 'price-agreements', 'leads', 'tenders'];

    public function __construct(private LeadQuery $leads) {}

    /**
     * The groups this user may search, in the fixed order (empty: no box at all, e.g. delivery).
     *
     * @return list<string>
     */
    public function groupsFor(User $user): array
    {
        return array_values(array_filter(self::GROUPS, fn (string $group): bool => match ($group) {
            'companies' => $user->can('customers.view') || $user->can('suppliers.view'),
            default => $user->can($group.'.view'),
        }));
    }

    public function groupLabel(string $group, User $user): string
    {
        if ($group !== 'companies') {
            return __('crm.nav.'.$group);
        }

        return match (true) {
            $user->can('customers.view') && $user->can('suppliers.view') => __('crm.search.group.companies'),
            $user->can('customers.view') => __('crm.nav.customers'),
            default => __('crm.nav.suppliers'),
        };
    }

    /**
     * The term as searched: trimmed, at most MAX_LENGTH characters.
     */
    public static function normalize(?string $term): string
    {
        return SearchTerm::clean(mb_substr(SearchTerm::clean($term), 0, self::MAX_LENGTH));
    }

    /**
     * @return list<array{key: string, label: string, exact: bool, rows: list<array<string, mixed>>, links: list<array{label: string, url: string}>}>
     */
    public function search(User $user, string $term): array
    {
        $term = self::normalize($term);

        if (! SearchTerm::isLongEnough($term)) {
            return [];
        }

        $groups = [];

        foreach ($this->groupsFor($user) as $key) {
            $rows = match ($key) {
                'offers' => $this->offers($user, $term),
                'orders' => $this->orders($user, $term),
                'companies' => $this->companies($user, $term),
                'products' => $this->products($term),
                'price-agreements' => $this->agreements($term),
                'leads' => $this->leadRows($user, $term),
                'tenders' => $this->tenders($user, $term),
            };

            if ($rows === []) {
                continue;
            }

            $groups[] = [
                'key' => $key,
                'label' => $this->groupLabel($key, $user),
                'exact' => collect($rows)->contains('exact', true),
                'rows' => array_slice($rows, 0, self::PER_GROUP),
                'links' => count($rows) > self::PER_GROUP ? $this->seeAll($key, $user, $term) : [],
            ];
        }

        // The group holding an exact match goes to the top; the others keep the fixed order.
        return [...array_values(array_filter($groups, fn (array $group): bool => $group['exact'])), ...array_values(array_filter($groups, fn (array $group): bool => ! $group['exact']))];
    }

    /**
     * A term that looks like a phone number (user, 2026-11-07): only digits, spaces, "+", "-" and parentheses, with at
     * least 5 digits. Only such a term matches company, contact and lead phones in the top-bar search.
     */
    public static function looksLikePhone(string $term): bool
    {
        return preg_match('/^[\d\s+\-()]+$/u', $term) === 1 && strlen((string) preg_replace('/\D+/', '', $term)) >= 5;
    }

    /**
     * The text with every match of the term wrapped in <mark>; everything else escaped.
     */
    public static function mark(?string $text, string $term): HtmlString
    {
        $text = (string) $text;

        if ($text === '' || ! SearchTerm::isLongEnough($term)) {
            return new HtmlString(e($text));
        }

        $parts = preg_split(SearchTerm::pattern($term), $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [[$text, 0]];
        $html = '';
        $position = 0;

        foreach ($parts as [$part, $offset]) {
            if ($offset > $position) {
                $html .= '<mark class="rounded-sm bg-yellow-200 text-ink">'.e(substr($text, $position, $offset - $position)).'</mark>';
            }

            $html .= e($part);
            $position = $offset + strlen($part);
        }

        return new HtmlString($html);
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function seeAll(string $key, User $user, string $term): array
    {
        $link = fn (string $route, string $label): array => ['label' => __('crm.search.see_all', ['group' => $label]), 'url' => route($route, ['q' => $term])];

        // Tenders: the list's default chip is "Faol"; the search found final ones too.
        if ($key === 'tenders') {
            return [['label' => __('crm.search.see_all', ['group' => __('crm.nav.tenders')]), 'url' => route('crm.tenders', ['q' => $term, 'f' => 'all'])]];
        }

        if ($key !== 'companies') {
            return [$link('crm.'.$key, __('crm.nav.'.$key))];
        }

        return array_values(array_filter([
            $user->can('customers.view') ? $link('crm.customers', __('crm.nav.customers')) : null,
            $user->can('suppliers.view') ? $link('crm.suppliers', __('crm.nav.suppliers')) : null,
        ]));
    }

    /**
     * Applies the list search (every spelling) and orders exact → active → inactive → newest change.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  array{0: string, 1: list<mixed>}  $exact
     * @param  array{0: string, 1: list<mixed>}  $inactive
     * @return Collection<int, TModel>
     */
    private function fetch(Builder $query, callable $search, array $exact, array $inactive): Collection
    {
        $search($query);

        return $query
            ->orderByRaw("case when {$exact[0]} then 0 when {$inactive[0]} then 2 else 1 end", [...$exact[1], ...$inactive[1]])
            ->orderByDesc($query->qualifyColumn('updated_at'))
            ->orderByDesc($query->qualifyColumn($query->getModel()->getKeyName()))
            ->limit(self::PER_GROUP + 1)
            ->get();
    }

    /**
     * "column in (every spelling of the term)" for the exact-match ranking.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function equals(string $column, string $term): array
    {
        $variants = SearchTerm::variants($term);

        return ["{$column} in (".implode(', ', array_fill(0, count($variants), '?')).')', $variants];
    }

    private static function same(?string $value, string $term): bool
    {
        return $value !== null && $value !== '' && SearchTerm::fold($value) === SearchTerm::fold($term);
    }

    private static function contains(?string $value, string $term): bool
    {
        return $value !== null && $value !== '' && str_contains(SearchTerm::fold($value), SearchTerm::fold($term));
    }

    /**
     * @param  array{label: string, tone: string}  $badge
     * @param  list<string>  $meta
     * @param  array{label: string, value: string}|null  $matched
     * @return array<string, mixed>
     */
    private static function row(string $url, string $title, array $meta, array $badge, bool $exact, bool $inactive, ?float $amount = null, ?array $matched = null, array $extraBadges = []): array
    {
        return [
            'url' => $url,
            'title' => $title,
            'meta' => array_values(array_filter($meta, fn (?string $part): bool => filled($part))),
            'matched' => $matched,
            'amount' => $amount,
            'badges' => [$badge, ...$extraBadges],
            'exact' => $exact,
            'inactive' => $inactive,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function offers(User $user, string $term): array
    {
        $query = Offer::query()->visibleTo($user)
            ->select(['offers.id', 'offers.number', 'offers.status', 'offers.company_id', 'offers.valid_until', 'offers.total', 'offers.archived_at', 'offers.updated_at'])
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name')]);

        $offers = $this->fetch(
            $query,
            fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $query->listSearch($variant)),
            self::equals('offers.number', $term),
            ['(offers.status in (?, ?) or offers.archived_at is not null)', [OfferStatus::Rejected->value, OfferStatus::Expired->value]],
        );

        return $offers->map(fn (Offer $offer): array => self::row(
            url: route('crm.offers.show', $offer),
            title: $offer->number,
            meta: [$offer->company?->displayName(), $offer->valid_until?->translatedFormat('j M Y')],
            badge: ['label' => $offer->status->label(), 'tone' => $offer->status->tone()],
            exact: self::same($offer->number, $term),
            inactive: in_array($offer->status, [OfferStatus::Rejected, OfferStatus::Expired], true) || $offer->isArchived(),
            amount: (float) $offer->total,
            extraBadges: $offer->isArchived() ? [['label' => __('crm.offers.archived'), 'tone' => 'muted']] : [],
        ))->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orders(User $user, string $term): array
    {
        [$contractSql, $contractBindings] = self::equals('number', $term);
        [$numberSql, $numberBindings] = self::equals('orders.number', $term);
        [$oneCSql, $oneCBindings] = self::equals('orders.external_1c_number', $term);

        $query = Order::query()->visibleTo($user)
            ->select(['orders.id', 'orders.number', 'orders.status', 'orders.company_id', 'orders.sales_contract_id', 'orders.external_1c_number', 'orders.total', 'orders.created_at', 'orders.updated_at'])
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name'), 'salesContract:id,number']);

        $orders = $this->fetch(
            $query,
            fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $query->listSearch($variant)),
            ["({$numberSql} or {$oneCSql} or orders.sales_contract_id in (select id from sales_contracts where {$contractSql}))", [...$numberBindings, ...$oneCBindings, ...$contractBindings]],
            ['orders.status = ?', [OrderStatus::Cancelled->value]],
        );

        return $orders->map(function (Order $order) use ($term): array {
            $contract = $order->salesContract?->number;
            $matched = match (true) {
                self::contains($order->number, $term) => null,
                self::contains($contract, $term) => ['label' => __('crm.search.matched.contract'), 'value' => $contract],
                self::contains($order->external_1c_number, $term) => ['label' => __('crm.search.matched.one_c'), 'value' => $order->external_1c_number],
                default => null,
            };

            return self::row(
                url: route('crm.orders.show', $order),
                title: $order->number,
                meta: [$order->company?->displayName(), $order->created_at?->translatedFormat('j M Y')],
                badge: ['label' => $order->status->label(), 'tone' => $order->status->tone()],
                exact: self::same($order->number, $term) || self::same($contract, $term) || self::same($order->external_1c_number, $term),
                inactive: $order->status === OrderStatus::Cancelled,
                amount: (float) $order->total,
                matched: $matched,
            );
        })->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function companies(User $user, string $term): array
    {
        $customers = $user->can('customers.view');
        $suppliers = $user->can('suppliers.view');
        // Phones only for a phone-like term (user, 2026-11-07): "Zebra ZD220" must not match a phone with 220 in it.
        $digits = self::looksLikePhone($term) ? (string) preg_replace('/\D+/', '', $term) : '';

        $query = Company::withTrashed()
            // S12b: investor-only companies only for investments.view.
            ->visibleTo($user)
            ->select(['id', 'legal_name', 'short_name', 'tax_id', 'phone', 'is_client', 'is_supplier', 'status', 'registration_status', 'deleted_at', 'updated_at'])
            // CompanyPolicy::view: the client side (incl. transport / other) needs customers.view, supplier-only needs suppliers.view.
            ->when(! $suppliers, fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('is_client', true)->orWhere('is_supplier', false)))
            ->when(! $customers, fn (Builder $query) => $query->where('is_supplier', true));

        $companies = $this->fetch(
            $query,
            fn (Builder $query) => $query->where(fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $query->searchWithPhones($variant, $digits))),
            self::equals('tax_id', $term),
            ['(deleted_at is not null or status = ? or registration_status <> ?)', [CompanyStatus::Blocked->value, RegistrationStatus::Approved->value]],
        );

        $contactPhones = $this->contactPhones($companies, $digits);

        return $companies->map(function (Company $company) use ($term, $digits, $contactPhones): array {
            $badge = match (true) {
                $company->trashed() => ['label' => __('companies.flags.archived'), 'tone' => 'muted'],
                $company->registration_status === RegistrationStatus::Rejected => ['label' => RegistrationStatus::Rejected->label(), 'tone' => 'bad'],
                $company->registration_status === RegistrationStatus::Pending => ['label' => __('companies.flags.pending'), 'tone' => 'warn'],
                $company->status === CompanyStatus::Blocked => ['label' => __('companies.flags.blocked'), 'tone' => 'bad'],
                default => ['label' => CompanyStatus::Active->label(), 'tone' => 'ok'],
            };

            $phone = $contactPhones[$company->id] ?? null;
            $matchedOwnFields = self::contains($company->legal_name, $term) || self::contains($company->short_name, $term) || self::contains($company->tax_id, $term)
                || (strlen($digits) >= SearchTerm::MIN_LENGTH && str_contains((string) $company->phone, $digits));

            return self::row(
                url: route('crm.clients.show', $company),
                title: $company->displayName(),
                meta: [
                    $company->tax_id ? __('companies.list.columns.stir').' '.$company->tax_id : null,
                    implode(' / ', array_filter([$company->is_client ? __('companies.list.columns.client') : null, $company->is_supplier ? __('companies.list.columns.supplier') : null])),
                ],
                badge: $badge,
                exact: self::same($company->tax_id, $term),
                inactive: $badge['tone'] !== 'ok',
                matched: ! $matchedOwnFields && $phone !== null ? ['label' => __('crm.search.matched.contact_phone'), 'value' => CompanyDetails::formatPhone($phone)] : null,
            );
        })->values()->all();
    }

    /**
     * The contact phone that matched, per company (one query, only for a term with 3+ digits).
     *
     * @param  Collection<int, Company>  $companies
     * @return array<int, string>
     */
    private function contactPhones(Collection $companies, string $digits): array
    {
        if (strlen($digits) < SearchTerm::MIN_LENGTH || $companies->isEmpty()) {
            return [];
        }

        return CompanyUser::query()
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->whereIn('company_user.company_id', $companies->modelKeys())
            ->where(fn (Builder $query) => $query->where('users.phone', 'like', "%{$digits}%")->orWhere('users.work_phone', 'like', "%{$digits}%"))
            ->orderBy('company_user.id')
            ->get(['company_user.company_id', 'users.phone', 'users.work_phone'])
            ->groupBy('company_id')
            ->map(function (Collection $contacts) use ($digits): string {
                $contact = $contacts->first();

                return str_contains((string) $contact->phone, $digits) ? (string) $contact->phone : (string) $contact->work_phone;
            })
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function products(string $term): array
    {
        [$skuSql, $skuBindings] = self::equals('products.sku', $term);
        [$barcodeSql, $barcodeBindings] = self::equals('products.barcode', $term);

        $query = Product::query()
            ->select(['products.id', 'products.name', 'products.sku', 'products.barcode', 'products.brand_id', 'products.status', 'products.updated_at'])
            ->with('brand:id,name');

        $products = $this->fetch(
            $query,
            fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $query->listSearch($variant)),
            ["({$skuSql} or {$barcodeSql})", [...$skuBindings, ...$barcodeBindings]],
            ['products.status = ?', [ProductStatus::Archived->value]],
        );

        return $products->map(fn (Product $product): array => self::row(
            url: route('crm.products.show', $product),
            title: $product->name,
            meta: ['SKU '.$product->sku, $product->brand?->name],
            badge: ['label' => $product->status->label(), 'tone' => $product->status->tone()],
            exact: self::same($product->sku, $term) || self::same($product->barcode, $term),
            inactive: $product->status === ProductStatus::Archived,
            matched: ! self::contains($product->name, $term) && ! self::contains($product->sku, $term) && self::contains($product->barcode, $term)
                ? ['label' => __('crm.search.matched.barcode'), 'value' => (string) $product->barcode]
                : null,
        ))->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function agreements(string $term): array
    {
        $query = PriceAgreement::query()
            ->select(['price_agreements.id', 'price_agreements.number', 'price_agreements.status', 'price_agreements.company_id', 'price_agreements.valid_from', 'price_agreements.valid_to', 'price_agreements.submitted_at', 'price_agreements.updated_at'])
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name')]);

        $agreements = $this->fetch(
            $query,
            fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $query->listSearch($variant)),
            self::equals('price_agreements.number', $term),
            ['price_agreements.status in (?, ?)', [PriceAgreementStatus::Expired->value, PriceAgreementStatus::Cancelled->value]],
        );

        return $agreements->map(fn (PriceAgreement $agreement): array => self::row(
            url: route('crm.price-agreements.show', $agreement),
            title: $agreement->number,
            meta: [$agreement->company?->displayName(), $agreement->valid_from?->translatedFormat('j M Y').' – '.$agreement->valid_to?->translatedFormat('j M Y')],
            badge: ['label' => $agreement->stateLabel(), 'tone' => $agreement->stateTone()],
            exact: self::same($agreement->number, $term),
            inactive: in_array($agreement->status, [PriceAgreementStatus::Expired, PriceAgreementStatus::Cancelled], true),
        ))->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leadRows(User $user, string $term): array
    {
        $query = Lead::query()->visibleTo($user)
            ->select(['leads.id', 'leads.name', 'leads.company_name', 'leads.contact_phone', 'leads.source', 'leads.kind', 'leads.status', 'leads.manager_id', 'leads.updated_at'])
            ->with(['manager:id,name', 'telegramAccount:id,lead_id,phone,username']);

        $leads = $this->fetch(
            $query,
            fn (Builder $query) => $this->leads->search($query, $term, withMessages: false, withPhones: self::looksLikePhone($term)),
            ['1 = 0', []],
            ['leads.status = ?', [LeadStatus::Lost->value]],
        );

        return $leads->map(function (Lead $lead): array {
            $phone = $lead->contact_phone ?: $lead->telegramAccount?->phone;

            return self::row(
                url: route('crm.leads.show', $lead),
                title: (string) $lead->name,
                meta: [
                    $phone ? CompanyDetails::formatPhone($phone) : ($lead->telegramAccount?->username ? '@'.$lead->telegramAccount->username : null),
                    $lead->kind?->label() ?? $lead->source?->label(),
                    $lead->manager?->name ?? __('leads.unassigned'),
                ],
                badge: ['label' => $lead->status->label(), 'tone' => $lead->status->tone()],
                exact: false,
                inactive: $lead->status === LeadStatus::Lost,
            );
        })->values()->all();
    }

    /**
     * Tenders (S15 spec screen 9 C): the list scope (Tender::visibleTo) and search; the full lot no. (trim, case, spaces
     * ignored) is the exact match; won / lost / cancelled rank as inactive. Row: "lot · title", then client · platform ·
     * deadline (preparing).
     *
     * @return list<array<string, mixed>>
     */
    private function tenders(User $user, string $term): array
    {
        $key = mb_strtolower((string) preg_replace('/\s+/u', '', $term));
        $query = Tender::query()->visibleTo($user)
            ->select(['tenders.id', 'tenders.title', 'tenders.external_ref', 'tenders.platform', 'tenders.status', 'tenders.company_id', 'tenders.deadline_at', 'tenders.manager_id', 'tenders.created_by', 'tenders.updated_at'])
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name')]);

        $tenders = $this->fetch(
            $query,
            fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $variant) => $query->listSearch($variant)),
            ["replace(lower(coalesce(tenders.external_ref, '')), ' ', '') = ?", [$key]],
            ['tenders.status in (?, ?, ?)', [TenderStatus::Won->value, TenderStatus::Lost->value, TenderStatus::Cancelled->value]],
        );

        return $tenders->map(fn (Tender $tender): array => self::row(
            url: route('crm.tenders.show', $tender),
            title: filled($tender->external_ref) ? $tender->external_ref.' · '.$tender->title : (string) $tender->title,
            meta: [
                $tender->company?->displayName(),
                $tender->platform,
                $tender->status === TenderStatus::Preparing ? __('tenders_ui.search_meta_deadline', ['date' => TenderView::moment($tender->deadline_at, false)]) : null,
            ],
            badge: ['label' => $tender->status->label(), 'tone' => $tender->status->tone()],
            exact: filled($tender->external_ref) && mb_strtolower((string) preg_replace('/\s+/u', '', (string) $tender->external_ref)) === $key,
            inactive: $tender->isFinal(),
        ))->values()->all();
    }
}
