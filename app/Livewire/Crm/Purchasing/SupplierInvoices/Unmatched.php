<?php

namespace App\Livewire\Crm\Purchasing\SupplierInvoices;

use App\Enums\ProductStatus;
use App\Enums\SupplierInvoiceLineType;
use App\Models\Product;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierProductAlias;
use App\Services\Documents\SupplierInvoiceMatcher;
use App\Services\Documents\SupplierProductAliases;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Search\SearchTerm;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /crm/supplier-invoices/unmatched (spec addendum screen 12, §9.3): every goods line no rule could link, across the
 * waiting invoices, grouped by supplier + normalised text (SupplierProductAliases::unmatched()). Picking a product and
 * "Bogʻlash" = linkLine(remember: true) on the group's first line: the dictionary entry is saved, every waiting line
 * with that text is linked and each touched invoice evaluated again (it may be approved automatically). The banner
 * lists the touched invoices with what each became. Lines of invoices with no supplier can't be remembered (open the
 * invoice). supplier-invoices.manage only (SupplierProductAliasPolicy, 403).
 */
#[Layout('layouts::crm')]
class Unmatched extends Component
{
    public const PER_PAGE = 50;

    #[Url(as: 'supplier', except: '')]
    public string $supplier = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public int $page = 1;

    public ?string $activeRow = null;

    public string $productSearch = '';

    public ?int $productId = null;

    /**
     * @var list<array{number: string, id: string, status: string, auto: bool}>
     */
    public array $result = [];

    public ?string $resultText = null;

    /**
     * @var array<string, string>
     */
    public array $rowErrors = [];

    public function mount(): void
    {
        $this->authorize('viewAny', SupplierProductAlias::class);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function rows(): Collection
    {
        $this->authorize('viewAny', SupplierProductAlias::class);
        $term = SearchTerm::isLongEnough($this->search) ? SupplierProductAlias::keyFor($this->search) : null;

        return app(SupplierProductAliases::class)->unmatched()
            ->when($this->supplier !== '', fn (Collection $rows) => $rows->filter(fn (array $row): bool => (string) ($row['company_id'] ?? '-') === $this->supplier))
            ->when($term !== null, fn (Collection $rows) => $rows->filter(fn (array $row): bool => str_contains($row['key'], $term)))
            ->map(fn (array $row): array => $row + ['row' => ($row['company_id'] ?? '-').'|'.md5($row['key'])])
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function allRows(): Collection
    {
        return app(SupplierProductAliases::class)->unmatched();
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

    public function updatedSupplier(): void
    {
        $this->page = 1;
    }

    public function updatedSearch(): void
    {
        $this->page = 1;
    }

    public function choose(string $row, ?int $productId = null): void
    {
        $this->activeRow = $row;
        $this->productId = $productId;
        $this->productSearch = '';
        unset($this->rowErrors[$row]);
    }

    public function pick(int $productId): void
    {
        $this->productId = $productId;
    }

    public function cancel(): void
    {
        $this->reset('activeRow', 'productId', 'productSearch');
    }

    public function link(SupplierProductAliases $aliases): void
    {
        $this->authorize('create', SupplierProductAlias::class);
        $row = $this->rows->firstWhere('row', $this->activeRow);
        $product = $this->productId === null ? null : Product::query()->find($this->productId);

        if ($row === null || $row['company_id'] === null) {
            $this->rowErrors[(string) $this->activeRow] = __('supplier_invoices.ui.unmatched.gone');
            $this->cancel();

            return;
        }

        if ($product === null || $product->status === ProductStatus::Archived) {
            $this->rowErrors[$row['row']] = __('supplier_invoices.ui.unmatched.pick_product');

            return;
        }

        $line = SupplierInvoiceItem::query()->where('line_type', SupplierInvoiceLineType::Goods->value)->whereNull('product_id')
            ->whereHas('supplierInvoice', fn ($query) => $query->where('company_id', $row['company_id'])
                ->whereIn('status', array_map(fn ($status) => $status->value, SupplierInvoice::OPEN_STATUSES)))
            ->orderBy('id')->get()
            ->first(fn (SupplierInvoiceItem $item): bool => SupplierProductAlias::keyFor(SupplierInvoiceMatcher::lineText($item)) === $row['key']);

        if ($line === null) {
            $alias = SupplierProductAlias::query()->with(['product:id,name', 'creator:id,name'])->where('company_id', $row['company_id'])->where('key', $row['key'])->first();
            $this->resultText = $alias ? __('supplier_invoices.ui.unmatched.already', ['product' => $alias->product?->name ?? '—', 'name' => $alias->creator?->name ?? '—']) : __('supplier_invoices.ui.unmatched.gone');
            $this->result = [];
            $this->cancel();
            unset($this->rows, $this->allRows);

            return;
        }

        try {
            $linked = $aliases->linkLine(auth()->user(), $line, $product, true);
        } catch (TransitionNotAllowed $exception) {
            $this->rowErrors[$row['row']] = $exception->getMessage();

            return;
        }

        $this->result = SupplierInvoice::query()->whereKey($linked['invoices'])->orderBy('number')->get()
            ->map(fn (SupplierInvoice $invoice): array => ['number' => $invoice->number, 'id' => $invoice->id, 'status' => $invoice->status->label(), 'auto' => (bool) $invoice->auto_approved])->all();
        $this->resultText = __('supplier_invoices.ui.unmatched.saved', ['text' => $row['text'], 'product' => $product->name]);
        $this->cancel();
        unset($this->rows, $this->allRows);
        $this->dispatch('si-row-linked');
    }

    public function render(): View
    {
        $rows = $this->rows;
        $pages = max(1, (int) ceil($rows->count() / self::PER_PAGE));
        $this->page = min(max(1, $this->page), $pages);

        return view('livewire.crm.purchasing.supplier-invoices.unmatched', [
            'pageRows' => $rows->slice(($this->page - 1) * self::PER_PAGE, self::PER_PAGE)->groupBy(fn (array $row): string => (string) ($row['company_id'] ?? '-')),
            'pages' => $pages,
            'total' => $rows->count(),
            'suppliers' => $this->allRows->groupBy(fn (array $row): string => (string) ($row['company_id'] ?? '-'))->map(fn (Collection $group): array => ['name' => $group->first()['company'], 'count' => $group->count()]),
            'unmatchedCount' => $this->allRows->count(),
        ])->title(__('supplier_invoices.ui.tabs.unmatched'));
    }
}
