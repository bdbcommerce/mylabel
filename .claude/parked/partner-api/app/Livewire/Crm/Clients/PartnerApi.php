<?php

namespace App\Livewire\Crm\Clients;

use App\Enums\ProductStatus;
use App\Models\Company;
use App\Models\PartnerFeed;
use App\Models\Product;
use App\Services\PartnerApi\PartnerFeedGenerator;
use App\Services\Pricing\PriceResolver;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Partner price API of one company (user, 2026-10-29), reached from the client card: the company's single API token
 * (issue, show once, revoke, regenerate), the endpoint URL, the products picked one by one, Save (stores the list and
 * generates the JSON file) and "Rebuild now". Admin for any company, a sales-manager only for companies they manage
 * (CompanyPolicy::managePartnerApi; else 403).
 */
#[Layout('layouts::crm')]
class PartnerApi extends Component
{
    #[Locked]
    public int $companyId;

    /**
     * Product ids on the list being edited (saved on Save).
     *
     * @var list<int>
     */
    public array $productIds = [];

    public string $productSearch = '';

    /**
     * The plain token right after it was issued; shown once, cleared by "Done".
     */
    public ?string $newToken = null;

    public ?string $saved = null;

    public function mount(Company $company): void
    {
        $this->authorize('managePartnerApi', $company);
        $this->companyId = $company->id;
        $this->productIds = $this->savedProductIds();
    }

    #[Computed]
    public function company(): Company
    {
        return Company::with(['manager:id,name', 'priceType:id,name'])->findOrFail($this->companyId);
    }

    #[Computed]
    public function feed(): ?PartnerFeed
    {
        return PartnerFeed::with('tokenCreator:id,name')->where('company_id', $this->companyId)->first();
    }

    /**
     * @return list<int>
     */
    private function savedProductIds(): array
    {
        return $this->feed?->feedProducts()->orderBy('id')->pluck('product_id')->map(fn ($id): int => (int) $id)->all() ?? [];
    }

    public function isDirty(): bool
    {
        return $this->productIds !== $this->savedProductIds();
    }

    /**
     * The picked products in list order, soft-deleted ones included (shown as unavailable).
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function pickedProducts(): Collection
    {
        $products = Product::withTrashed()->with('brand:id,name')->withCount('images')->whereIn('id', $this->productIds)->get()->keyBy('id');

        return new Collection(array_values(array_filter(array_map(fn (int $id): ?Product => $products->get($id), $this->productIds))));
    }

    /**
     * The partner's price of each picked product that is still available (same rules as the file).
     *
     * @return array<int, \App\Services\Pricing\ResolvedPrice>
     */
    #[Computed]
    public function pickedPrices(): array
    {
        $available = $this->pickedProducts->filter(fn (Product $product): bool => $product->isQuotable());

        return $available->isEmpty() ? [] : app(PriceResolver::class)->resolveMany(
            $this->company,
            $available->mapWithKeys(fn (Product $product): array => [$product->id => [$product, 1]])->all(),
        );
    }

    /**
     * Active products matching the search (SKU, name or barcode; from 3 characters, at most 20).
     *
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        if (! SearchTerm::isLongEnough($this->productSearch)) {
            return new Collection;
        }

        $query = Product::query()->with('brand:id,name')->where('status', ProductStatus::Active);
        SearchTerm::apply($query, $this->productSearch, function (Builder $query, string $term): void {
            SearchTerm::like($query, 'sku', $term);
            SearchTerm::like($query, 'name', $term, or: true);
            SearchTerm::like($query, 'barcode', $term, or: true);
        });

        return $query->orderBy('name')->limit(SearchTerm::LIMIT)->get();
    }

    public function addProduct(int $productId): ?string
    {
        $this->authorizeCompany();

        $product = Product::find($productId);

        if ($product === null || ! $product->isQuotable()) {
            return __('partner_api.errors.product_unavailable');
        }

        if (! in_array($product->id, $this->productIds, true)) {
            $this->productIds[] = $product->id;
        }

        $this->saved = null;
        unset($this->pickedProducts, $this->pickedPrices);

        return null;
    }

    public function removeProduct(int $productId): void
    {
        $this->authorizeCompany();

        $this->productIds = array_values(array_filter($this->productIds, fn (int $id): bool => $id !== $productId));
        $this->saved = null;
        unset($this->pickedProducts, $this->pickedPrices);
    }

    /**
     * Store the list and generate the partner's file from it.
     */
    public function save(PartnerFeedGenerator $generator): void
    {
        $this->authorizeCompany();

        // Only products that still exist; a product deleted for good meanwhile drops off the list.
        $ids = Product::withTrashed()->whereIn('id', $this->productIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $this->productIds = array_values(array_filter($this->productIds, fn (int $id): bool => in_array($id, $ids, true)));

        $feed = DB::transaction(function (): PartnerFeed {
            $feed = $this->feedForWriting();
            $feed->feedProducts()->whereNotIn('product_id', $this->productIds)->delete();
            $existing = $feed->feedProducts()->pluck('product_id')->map(fn ($id): int => (int) $id)->all();

            foreach (array_diff($this->productIds, $existing) as $productId) {
                $feed->feedProducts()->create(['product_id' => $productId, 'added_by' => auth()->id()]);
            }

            return $feed;
        });

        $generator->generate($feed);
        $this->refreshFeed();
        $this->saved = __('partner_api.saved', ['count' => $this->feed->product_count]);
    }

    public function rebuild(PartnerFeedGenerator $generator): ?string
    {
        $this->authorizeCompany();

        if ($this->feed === null) {
            return __('partner_api.errors.save_first');
        }

        $generator->generate($this->feed);
        $this->refreshFeed();
        $this->saved = __('partner_api.rebuilt', ['count' => $this->feed->product_count]);

        return null;
    }

    /**
     * Issue the token (or a new one, which stops the old one at once). The plain token is kept only for this view.
     */
    public function issueToken(): void
    {
        $this->authorizeCompany();

        $this->newToken = $this->feedForWriting()->issueToken(auth()->user());
        $this->refreshFeed();
    }

    public function revokeToken(): ?string
    {
        $this->authorizeCompany();

        if (! $this->feed?->hasToken()) {
            return __('partner_api.errors.no_token');
        }

        $this->feed->revokeToken();
        $this->newToken = null;
        $this->refreshFeed();

        return null;
    }

    public function forgetNewToken(): void
    {
        $this->newToken = null;
    }

    private function feedForWriting(): PartnerFeed
    {
        return PartnerFeed::firstOrCreate(['company_id' => $this->companyId], ['created_by' => auth()->id()]);
    }

    private function refreshFeed(): void
    {
        unset($this->feed, $this->pickedProducts, $this->pickedPrices);
    }

    /**
     * Every action re-checks the company (the manager may have changed since the page opened).
     */
    private function authorizeCompany(): void
    {
        unset($this->company);
        $this->authorize('managePartnerApi', $this->company);
    }

    public function render(): View
    {
        return view('livewire.crm.clients.partner-api', [
            'endpoint' => route('partner-api.products'),
            'skipped' => $this->feed?->skipped_product_ids ?? [],
            'dirty' => $this->isDirty(),
            'canManageImages' => auth()->user()->can('products.manage'),
        ])->title(__('partner_api.title').' · '.$this->company->displayName());
    }
}
