<?php

namespace App\Livewire\Crm\Products;

use App\Enums\ProductBadge;
use App\Enums\ProductStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Pricing\SaasCalculator;
use App\Services\Products\ProductEditor;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Products list (S7, user 2026-11-04), products.view: search from 3 characters (name, SKU, barcode; SearchTerm
 * rules), filters category (with its sub-categories), brand, status, badge, "missing translation" and "no photo"
 * (no uploaded photo: drawn images don't count, S11b Q10),
 * all in the URL; cards below sm. Each row links to the product page, its photos (products.manage), the SaaS rates
 * (admin, SaaS products) and the shop (visible products only).
 *
 * Bulk edit (products.manage): tick rows, pick category / brand / status / badge and a value, confirm with the count;
 * ProductEditor::bulkUpdate() re-checks the permission and validity of every row and reports the skipped ones.
 */
#[Layout('layouts::crm')]
class Index extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $category = '';

    #[Url(except: '')]
    public string $brand = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $badge = '';

    #[Url(as: 'missing', except: false)]
    public bool $missingTranslation = false;

    #[Url(as: 'nophoto', except: false)]
    public bool $noPhoto = false;

    /**
     * Ticked product ids (kept across pages, at most ProductEditor::BULK_LIMIT).
     *
     * @var list<int>
     */
    public array $selected = [];

    public string $bulkField = 'status';

    public string $bulkValue = '';

    public ?string $notice = null;

    /** @var list<array{sku: string, reason: string}> */
    public array $skipped = [];

    public function mount(): void
    {
        $this->authorize('products.view');
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'category', 'brand', 'status', 'badge', 'missingTranslation', 'noPhoto'], true)) {
            $this->resetPage();
        }

        if (str_starts_with($property, 'selected')) {
            $this->selected = array_slice(array_values(array_unique(array_map('intval', $this->selected))), 0, ProductEditor::BULK_LIMIT);
        }

        if ($property === 'bulkField') {
            $this->bulkValue = '';
            $this->resetErrorBag();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'category', 'brand', 'status', 'badge', 'missingTranslation', 'noPhoto');
        $this->resetPage();
    }

    /**
     * Tick or untick every product of the current page.
     */
    public function togglePage(): void
    {
        $this->authorize('products.manage');

        $pageIds = $this->products->getCollection()->pluck('id')->all();
        $allTicked = array_diff($pageIds, $this->selected) === [];

        $this->selected = $allTicked
            ? array_values(array_diff($this->selected, $pageIds))
            : array_slice(array_values(array_unique([...$this->selected, ...$pageIds])), 0, ProductEditor::BULK_LIMIT);
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    /**
     * Apply the bulk edit (after the confirm modal). A string is shown in the dialog as an error.
     */
    public function applyBulk(ProductEditor $editor): ?string
    {
        $this->authorize('products.manage');
        $this->notice = null;
        $this->skipped = [];

        try {
            $result = $editor->bulkUpdate(auth()->user(), $this->selected, $this->bulkField, $this->bulkValue);
        } catch (ValidationException $exception) {
            return (string) collect($exception->errors())->flatten()->first();
        }

        $this->notice = trans_choice('products.bulk.done', $result['updated'], ['count' => $result['updated']]);
        $this->skipped = $result['skipped'];
        // The skipped rows stay ticked, so staff can fix them and try again.
        $this->selected = Product::query()->whereIn('sku', array_column($result['skipped'], 'sku'))->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        unset($this->products);

        return null;
    }

    /**
     * @return LengthAwarePaginator<int, Product>
     */
    #[Computed]
    public function products(): LengthAwarePaginator
    {
        $search = SearchTerm::clean($this->search);
        $category = ctype_digit($this->category) ? Category::find((int) $this->category) : null;

        return Product::query()
            ->with(['category.parent', 'brand:id,name', 'images' => fn ($query) => $query->where('is_main', true)])
            ->when(SearchTerm::isLongEnough($search), fn (Builder $query) => SearchTerm::apply($query, $search, fn (Builder $query, string $term) => $query->listSearch($term)))
            ->when($category, fn (Builder $query, Category $category) => $query->whereIn('category_id', [$category->id, ...$category->children()->pluck('id')->all()]))
            ->when($this->brand === 'none', fn (Builder $query) => $query->whereNull('brand_id'))
            ->when(ctype_digit($this->brand), fn (Builder $query) => $query->where('brand_id', (int) $this->brand))
            ->when(ProductStatus::tryFrom($this->status), fn (Builder $query, ProductStatus $status) => $query->where('status', $status))
            ->when($this->badge === 'none', fn (Builder $query) => $query->whereNull('badge'))
            ->when(ProductBadge::tryFrom($this->badge), fn (Builder $query, ProductBadge $badge) => $query->where('badge', $badge))
            ->when($this->missingTranslation, fn (Builder $query) => $query->missingTranslation())
            ->when($this->noPhoto, fn (Builder $query) => $query->doesntHave('uploadedImages'))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(self::PER_PAGE);
    }

    /**
     * Categories for the filter and the bulk edit: top level first, each followed by its sub-categories.
     *
     * @return Collection<int, Category>
     */
    #[Computed]
    public function categories(): Collection
    {
        $all = Category::query()->orderBy('sort')->orderBy('name')->get();
        $sorted = new Collection;

        foreach ($all->whereNull('parent_id') as $top) {
            $sorted->push($top);
            $all->where('parent_id', $top->id)->each(fn (Category $child) => $sorted->push($child));
        }

        return $sorted;
    }

    public function hasFilters(): bool
    {
        return $this->category !== '' || $this->brand !== '' || $this->status !== '' || $this->badge !== ''
            || $this->missingTranslation || $this->noPhoto || SearchTerm::isLongEnough($this->search);
    }

    /**
     * The values offered for the chosen bulk field: value => label.
     *
     * @return array<string, string>
     */
    public function bulkOptions(): array
    {
        return match ($this->bulkField) {
            'category' => $this->categories->mapWithKeys(fn (Category $category): array => [(string) $category->id => ($category->parent_id ? '— ' : '').$category->displayName()])->all(),
            'brand' => ['' => __('products.list.no_brand')] + Brand::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn ($name, $id): array => [(string) $id => $name])->all(),
            'status' => collect(ProductStatus::cases())->mapWithKeys(fn (ProductStatus $status): array => [$status->value => $status->label()])->all(),
            'badge' => ['' => __('products.list.no_badge')] + collect(ProductBadge::cases())->mapWithKeys(fn (ProductBadge $badge): array => [$badge->value => $badge->label()])->all(),
            default => [],
        };
    }

    public function render(): View
    {
        return view('livewire.crm.products.index', [
            'canManage' => (bool) auth()->user()?->can('products.manage'),
            'isAdmin' => (bool) auth()->user()?->can('admin-only'),
            'saasCategoryIds' => SaasCalculator::saasCategoryIds(),
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
            'searchTooShort' => SearchTerm::clean($this->search) !== '' && ! SearchTerm::isLongEnough($this->search),
        ])->title(__('crm.nav.products'));
    }
}
