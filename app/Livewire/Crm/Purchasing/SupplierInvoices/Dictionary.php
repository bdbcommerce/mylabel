<?php

namespace App\Livewire\Crm\Purchasing\SupplierInvoices;

use App\Enums\ProductStatus;
use App\Models\Company;
use App\Models\Product;
use App\Models\SupplierProductAlias;
use App\Services\Documents\SupplierProductAliases;
use App\Services\Search\SearchTerm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * /crm/supplier-invoices/dictionary (spec addendum screen 13, §9.4): the matching dictionary per supplier — the
 * supplier's text → our product (archived products badged; the matcher skips them), who added / changed it. Edit
 * (another product) and delete via the ⋮ menu through SupplierProductAliases; neither touches invoices already
 * linked. No "add" button: entries come from linking. supplier-invoices.manage only (SupplierProductAliasPolicy, 403).
 */
#[Layout('layouts::crm')]
class Dictionary extends Component
{
    use WithPagination;

    #[Url(as: 'supplier', except: '')]
    public string $supplier = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public ?int $editId = null;

    public string $productSearch = '';

    public ?int $productId = null;

    public ?string $notice = null;

    public function mount(): void
    {
        $this->authorize('viewAny', SupplierProductAlias::class);
    }

    public function updatedSupplier(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, SupplierProductAlias>
     */
    #[Computed]
    public function entries(): LengthAwarePaginator
    {
        $this->authorize('viewAny', SupplierProductAlias::class);
        $term = SearchTerm::clean($this->search);

        return SupplierProductAlias::query()
            ->with(['company' => fn ($query) => $query->withTrashed()->select('id', 'legal_name', 'short_name'), 'product' => fn ($query) => $query->withTrashed()->select('id', 'name', 'sku', 'status', 'deleted_at'), 'creator:id,name', 'updater:id,name'])
            ->when($this->supplier !== '', fn (Builder $query) => $query->where('company_id', (int) $this->supplier))
            ->when(SearchTerm::isLongEnough($term), fn (Builder $query) => SearchTerm::apply($query, $term, fn (Builder $query, string $part) => $query->where(fn (Builder $query) => $query
                ->where('text', 'like', "%{$part}%")
                ->orWhereIn('product_id', Product::query()->withTrashed()->listSearch($part)->select('id')))))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(50);
    }

    /**
     * Suppliers that have entries, with counts (the filter).
     *
     * @return Collection<int, array{id: int, name: string, count: int}>
     */
    #[Computed]
    public function suppliers(): Collection
    {
        $counts = SupplierProductAlias::query()->selectRaw('company_id, count(*) as entries')->groupBy('company_id')->pluck('entries', 'company_id');

        return Company::query()->withTrashed()->whereIn('id', $counts->keys())->orderBy('legal_name')->get(['id', 'legal_name', 'short_name'])
            ->map(fn (Company $company): array => ['id' => (int) $company->id, 'name' => $company->displayName(), 'count' => (int) $counts[$company->id]]);
    }

    /**
     * @return Collection<int, Product>
     */
    #[Computed]
    public function productResults(): Collection
    {
        $term = SearchTerm::clean($this->productSearch);

        if (! SearchTerm::isLongEnough($term)) {
            return collect();
        }

        $query = Product::query();
        SearchTerm::apply($query, $term, fn ($query, string $part) => $query->listSearch($part));

        return $query->orderBy('name')->limit(20)->get(['id', 'name', 'sku', 'status']);
    }

    public function edit(int $id): void
    {
        $alias = SupplierProductAlias::query()->findOrFail($id);
        $this->authorize('update', $alias);
        $this->editId = $alias->id;
        $this->productId = $alias->product_id === null ? null : (int) $alias->product_id;
        $this->productSearch = '';
    }

    public function pick(int $productId): void
    {
        $this->productId = $productId;
    }

    public function closeEdit(): void
    {
        $this->reset('editId', 'productId', 'productSearch');
    }

    public function saveEdit(SupplierProductAliases $aliases): void
    {
        $alias = SupplierProductAlias::query()->findOrFail($this->editId);
        $product = $this->productId === null ? null : Product::query()->find($this->productId);

        if ($product === null || $product->status === ProductStatus::Archived) {
            $this->addError('product', __('supplier_invoices.ui.unmatched.pick_product'));

            return;
        }

        $aliases->update(auth()->user(), $alias, $product);
        $this->closeEdit();
        $this->notice = __('supplier_invoices.ui.dictionary.saved');
        unset($this->entries);
    }

    /**
     * @throws AuthorizationException
     */
    public function delete(SupplierProductAliases $aliases, int $id): ?string
    {
        $alias = SupplierProductAlias::query()->find($id);

        if ($alias !== null) {
            $aliases->delete(auth()->user(), $alias);
        }

        $this->notice = __('supplier_invoices.ui.dictionary.deleted');
        unset($this->entries, $this->suppliers);

        return null;
    }

    public function render(): View
    {
        return view('livewire.crm.purchasing.supplier-invoices.dictionary')->title(__('supplier_invoices.ui.tabs.dictionary'));
    }
}
